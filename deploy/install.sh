#!/usr/bin/env bash
# Fresh installation only. Downloads current main into a temporary checkout.
# PHP snippets intentionally use single quotes so PHP, not the shell, expands variables.
# shellcheck disable=SC2016
set -Eeuo pipefail

SOURCE_ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
APP_DIR=/opt/namingo-reseller-api
CADDY_LOCAL_CA=/var/lib/caddy/.local/share/caddy/pki/authorities/local/root.crt

fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

section() {
  printf '\n==================================================\n %s\n==================================================\n\n' "$*" >&3
}

log() {
  if [[ -t 1 ]]; then
    printf '\n\033[1;32m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"
  else
    printf '\n[%s] %s\n' "$(date +%H:%M:%S)" "$*"
  fi
}

ask_admin_name() {
  local value
  while true; do
    printf 'Enter administrator username [administrator]: ' >&3
    IFS= read -r value <&3 || fail 'Could not read administrator username.'
    value=${value:-administrator}
    if [[ $value =~ ^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$ ]]; then
      printf '%s' "$value"
      return
    fi
    printf 'Username must contain 3-64 safe ASCII characters. Please try again.\n' >&3
  done
}

ask_currency() {
  local value
  while true; do
    printf 'Enter wallet currency [EUR]: ' >&3
    IFS= read -r value <&3 || fail 'Could not read currency.'
    value=${value:-EUR}; value=${value^^}
    if [[ $value =~ ^[A-Z]{3}$ ]]; then
      printf '%s' "$value"
      return
    fi
    printf 'Currency must be a three-letter code. Please try again.\n' >&3
  done
}

os_codename() {
  case "$1:$2" in
    ubuntu:26.04) echo resolute ;;
    debian:13) echo trixie ;;
    *) return 1 ;;
  esac
}

valid_hostname() {
  local host=$1 dev=${2:-0} label
  [[ ${#host} -le 253 && -n $host && $host != *..* && $host != *[!a-z0-9.-]* && $host != *[.] ]] || return 1
  [[ $dev == 1 || $host == *.* ]] || return 1
  [[ ${host##*.} == *[a-z]* ]] || return 1
  local -a labels
  IFS=. read -r -a labels <<< "$host"
  for label in "${labels[@]}"; do
    [[ ${#label} -ge 1 && ${#label} -le 63 && $label != -* && $label != *- ]] || return 1
  done
}

ask_hostname() {
  local prompt=$1 default=${2:-} dev=${3:-0} value
  while true; do
    printf '%s%s: ' "$prompt" "${default:+ [$default]}" >&3
    IFS= read -r value <&3 || fail 'Could not read hostname.'
    value=${value:-$default}; value=${value,,}
    if valid_hostname "$value" "$dev"; then printf '%s' "$value"; return; fi
    printf 'Enter a DNS hostname, such as panel.example.com, without a scheme, port or path.\n' >&3
  done
}

# Never let caller DB_* variables redirect setup away from the generated local .env.
manage() {
  runuser -u namingo-api -- env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin \
    /usr/bin/php8.5 "$APP_DIR/bin/manage.php" "$@"
}

db_root() {
  mariadb --no-defaults --protocol=socket --socket=/run/mysqld/mysqld.sock --user=root "$@"
}

# Reuse the same conflict checks before packages in shared mode and before DB creation.
check_database_available() {
  local schemas users
  schemas=$(db_root --batch --skip-column-names -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='namingo_api'") \
    || fail 'Cannot inspect local MariaDB as root.'
  [[ $schemas == 0 ]] || fail 'Database namingo_api already exists; refusing to replace its data or credentials.'
  users=$(db_root --batch --skip-column-names -e "SELECT COUNT(*) FROM mysql.user WHERE User='namingo_api'") \
    || fail 'Cannot inspect local MariaDB users as root.'
  [[ $users == 0 ]] || fail 'Database user namingo_api already exists; refusing to change its password.'
}

check_api_port() {
  local listeners
  listeners=$(ss -H -ltn 'sport = :9501' 2>&1) || fail 'Cannot inspect TCP port 9501.'
  [[ -z $listeners ]] || fail 'TCP port 9501 is occupied or could not be inspected.'
}

# Caddy may already own 80/443; another web listener must not compete with it.
check_shared_web_ports() {
  local listeners listener
  listeners=$(ss -H -ltnp '( sport = :80 or sport = :443 )' 2>&1) \
    || fail 'Cannot inspect Caddy TCP ports 80/443.'
  while IFS= read -r listener; do
    [[ -z $listener || $listener == *'("caddy",pid='* ]] \
      || fail 'A non-Caddy listener occupies TCP port 80 or 443, or the owner could not be inspected.'
  done <<< "$listeners"
}

shared_host_preflight() {
  local service tool path
  for tool in caddy php8.5 mariadb curl ss; do
    command -v "$tool" >/dev/null || fail "Shared mode requires $tool to be installed."
  done
  for service in caddy mariadb php8.5-fpm; do
    systemctl is-active --quiet "$service" || fail "Shared mode requires the existing $service service to be running."
  done
  [[ -f /etc/caddy/Caddyfile ]] || fail 'Shared mode requires /etc/caddy/Caddyfile.'
  for path in "$APP_DIR" /var/lib/namingo-api /run/php/namingo-reseller.sock \
      /etc/cron.d/namingo-reseller-{invoicing,renewals,support} \
      /etc/logrotate.d/namingo-reseller-{invoicing,renewals} /var/log/namingo-{invoicing,renewals}.log; do
    [[ ! -e $path && ! -L $path ]] || fail "Shared mode will not overwrite existing path: $path"
  done
  for service in namingo-api namingo-panel; do
    if getent passwd "$service" >/dev/null || getent group "$service" >/dev/null; then
      fail "Shared mode will not reuse existing account or group: $service"
    fi
  done
  check_api_port
  check_shared_web_ports
  check_database_available
}

# Compare the active Caddy JSON with its on-disk configuration and reject host
# collisions (including wildcard matches). Generic hostless fallback routes are OK.
check_caddy_hosts() {
  php8.5 -r '
    $disk = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $live = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($disk) || $disk != $live) {
        fwrite(STDERR, "Active Caddy configuration differs from the Caddyfile; reconcile it before installing.\n");
        exit(1);
    }
    $hosts = array_slice($argv, 3);
    $visit = static function (array $node) use (&$visit, $hosts): void {
        foreach ($node as $key => $value) {
            if ($key === "host" && is_array($value)) {
                foreach ($value as $pattern) {
                    if (!is_string($pattern)) continue;
                    foreach ($hosts as $host) {
                        if (fnmatch(strtolower($pattern), strtolower($host))) {
                            fwrite(STDERR, "Caddy hostname conflict: $host matches $pattern.\n");
                            exit(1);
                        }
                    }
                }
            }
            if (is_array($value)) $visit($value);
        }
    };
    $visit($disk["apps"]["http"]["servers"] ?? []);
  ' "$@"
}

shared_caddy_preflight() (
  local work
  umask 077
  work=$(mktemp -d)
  trap 'rm -rf -- "$work"' EXIT
  caddy adapt --config /etc/caddy/Caddyfile --adapter caddyfile >"$work/disk.json" \
    || fail 'Cannot adapt the existing Caddyfile.'
  curl -fsS --noproxy '*' --max-time 5 http://127.0.0.1:2019/config/ >"$work/live.json" \
    || fail 'Shared mode requires the standard local Caddy admin API to verify the running configuration.'
  check_caddy_hosts "$work/disk.json" "$work/live.json" "$1" "$2" \
    || fail 'Resolve the Caddy configuration or hostname conflict before installing.'
)

# Append only the new site blocks, avoiding duplicate imports on hosts that
# already import every file in /etc/caddy/sites. Validate before touching Caddyfile.
install_shared_caddy() (
  local candidate backup
  candidate=$(mktemp /etc/caddy/.namingo-shared.XXXXXX)
  trap 'rm -f -- "$candidate"' EXIT
  backup="/etc/caddy/Caddyfile.before-namingo-$(date +%Y%m%d%H%M%S)"
  { cat /etc/caddy/Caddyfile; printf '\n'; render_caddy "$@"; } >"$candidate"
  caddy validate --config "$candidate" --adapter caddyfile || fail 'Combined Caddy configuration is invalid.'
  [[ ! -e $backup && ! -L $backup ]] || fail "Caddy backup already exists: $backup"
  cp -aL /etc/caddy/Caddyfile "$backup"
  if ! { printf '\n'; render_caddy "$@"; } >>/etc/caddy/Caddyfile || ! systemctl reload caddy; then
    cat "$backup" >/etc/caddy/Caddyfile
    fail "Caddy configuration update or reload failed; restored the original Caddyfile from $backup."
  fi
)

render_env() {
  sed -e "s|^APP_MASTER_KEY=.*|APP_MASTER_KEY=$1|" \
      -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$2|" \
      -e 's|^API_TRUSTED_PROXIES=.*|API_TRUSTED_PROXIES=127.0.0.1|' \
      -e "s|^PLATFORM_MODE=.*|PLATFORM_MODE=${4:-reseller}|" \
      -e "s|^PANEL_ORIGIN=.*|PANEL_ORIGIN=https://$3|" "$SOURCE_ROOT/.env.example"
}

render_fpm() {
  cat <<'POOL'
[namingo-reseller]
user = namingo-panel
group = namingo-api
listen = /run/php/namingo-reseller.sock
listen.owner = caddy
listen.group = caddy
listen.mode = 0660
pm = ondemand
pm.max_children = 8
pm.process_idle_timeout = 10s
pm.max_requests = 500
clear_env = yes
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
POOL
}

render_caddy() {
  local tls_line=
  if [[ ${3:-0} == 1 ]]; then tls_line=$'    tls internal\n'; fi
  cat <<CADDY
$1 {
${tls_line}    request_body {
        max_size 256KB
    }
    reverse_proxy 127.0.0.1:9501 {
        header_up X-Forwarded-For {remote_host}
    }
    header {
        -Server
        Strict-Transport-Security "max-age=31536000"
        X-Content-Type-Options nosniff
    }
}

$2 {
${tls_line}    root * $APP_DIR/panel/public
    request_body {
        max_size 256KB
    }
    php_fastcgi unix//run/php/namingo-reseller.sock {
        env HTTPS on
    }
    encode zstd gzip
    file_server
    header {
        -Server
        Strict-Transport-Security "max-age=31536000"
        X-Content-Type-Options nosniff
        X-Frame-Options DENY
        Referrer-Policy same-origin
    }
}
CADDY
}

confirm_license() {
  local license_answer
  exec 3<>/dev/tty || fail 'An interactive terminal is required for license acceptance.'
  printf '\n==== Namingo Reseller / Namingo One ====\n\n' >&3
  printf 'This tool will guide you through installing Namingo with its integrated panel and API.\n' >&3
  printf '\nNamingo Reseller is licensed under PolyForm Noncommercial 1.0.0.\n' >&3
  printf 'Read the license at:\n  https://polyformproject.org/licenses/noncommercial/1.0.0\n\n' >&3
  printf 'Commercial use requires separate written permission from Terbora Ltd.\n' >&3
  printf 'For commercial licensing, contact hello@terbora.com.\n\n' >&3
  printf 'Do you accept the PolyForm Noncommercial License 1.0.0 terms? [y/N]: ' >&3
  IFS= read -r license_answer <&3 || fail 'Could not read license response.'
  [[ $license_answer == [yY] || $license_answer == [yY][eE][sS] ]] \
    || fail 'License terms not accepted; installation cancelled before making changes.'
}

choose_platform_mode() {
  local platform_mode
  if [[ ${1:-0} == 1 ]]; then
    printf '%s\n' registrar
    return
  fi
  printf '\nPlease choose the platform mode you plan to use:\n\n' >&3
  printf '  reseller  - domain reseller panel and API\n  registrar - Namingo One registrar panel and API\n\n' >&3
  while true; do
    printf 'Enter your choice [reseller/registrar] (default: reseller): ' >&3
    IFS= read -r platform_mode <&3 || fail 'Could not read platform mode.'
    platform_mode=${platform_mode:-reseller}
    case $platform_mode in
      reseller|registrar) printf '%s\n' "$platform_mode"; return ;;
    esac
    printf 'Enter reseller or registrar.\n' >&3
  done
}

main() {
  local dev=0 license_accepted=0 registrar_only=0 shared=0
  while (($#)); do
    case $1 in
      --dev) dev=1 ;;
      --shared) shared=1 ;;
      --registrar) registrar_only=1 ;;
      --license-accepted) license_accepted=1 ;;
      *) fail 'Unknown argument. Use --help.' ;;
    esac
    shift
  done
  [[ ${EUID} -eq 0 ]] || fail 'Run this installer as root.'
  [[ -d /run/systemd/system ]] || fail 'A booted systemd host is required.'
  # shellcheck disable=SC1091
  . /etc/os-release
  local codename
  codename=$(os_codename "$ID" "$VERSION_ID") || fail 'Supported systems: Ubuntu 26.04 and Debian 13.'
  [[ -f $SOURCE_ROOT/composer.lock && -f $SOURCE_ROOT/bin/manage.php ]] || fail 'Run this script from a complete reseller checkout.'
  [[ ! -e $APP_DIR/.env && ! -L $APP_DIR/.env && ! -e /etc/systemd/system/namingo-reseller-api.service \
      && ! -e /etc/php/8.5/fpm/pool.d/namingo-reseller.conf && ! -e /etc/caddy/sites/namingo-reseller.caddy ]] \
    || fail 'An installation already exists. Use deploy/upgrade.sh from a separate updated checkout; this installer does not replace it.'
  if grep -RqsE 'ppa\.launchpad(content)?\.net/ondrej/php|ppa:ondrej/php' /etc/apt/sources.list /etc/apt/sources.list.d 2>/dev/null; then
    fail 'Remove the old ondrej/php PPA before installing from packages.sury.org/php.'
  fi
  for service in nginx apache2; do
    if systemctl is-active --quiet "$service"; then fail "Stop $service before installing Caddy on ports 80/443."; fi
  done
  exec 3<>/dev/tty || fail 'An interactive terminal is required for configuration.'
  [[ -f $SOURCE_ROOT/LICENSE ]] || fail 'LICENSE file missing from installer source.'
  if [[ $license_accepted == 0 ]]; then
    confirm_license
  fi
  if [[ $shared == 1 ]]; then
    shared_host_preflight
    printf "\nShared-server mode: reusing existing Caddy, MariaDB and PHP 8.5.\n" >&3
  fi
  local panel_host api_host admin_name currency platform_mode answer
  platform_mode=$(choose_platform_mode "$registrar_only")
  section 'Namingo Domains'
  if [[ $dev == 1 ]]; then
    printf 'Before continuing, point both hostnames to this server using private DNS or a hosts file.\n\n' >&3
  else
    printf 'Before continuing, make sure the required domains already point to this server:\n\n' >&3
  fi
  printf '1. Your panel domain, for example: example.com or cp.example.com\n2. API service domain, for example: api.example.com\n\n' >&3
  panel_host=$(ask_hostname 'Enter the domain where the system will be installed (e.g., example.com or cp.example.com)' '' "$dev")
  while true; do
    api_host=$(ask_hostname 'Enter the API service domain' "api.${panel_host#panel.}" "$dev")
    [[ $api_host != "$panel_host" ]] && break
    printf 'Use different API and panel hostnames.\n' >&3
  done
  if [[ $shared == 1 ]]; then shared_caddy_preflight "$api_host" "$panel_host"; fi
  section "Namingo ${platform_mode^} Admin Account"
  admin_name=$(ask_admin_name)
  currency=$(ask_currency)
  printf '\nYou will set and confirm the shared API/panel administrator password during installation.\n' >&3
  local tls_summary
  if [[ $dev == 1 ]]; then
    tls_summary='Private lab mode: Caddy will issue certificates with its internal CA. Point both names at this server using private DNS or a hosts file.'
  else
    tls_summary='Both DNS A/AAAA records must point here, and inbound TCP 80/443 must be reachable. Caddy will obtain public HTTPS certificates.'
  fi
  section 'Installation Summary'
  if [[ $shared == 1 ]]; then
    printf 'Shared-server installation: existing APT repositories will be reused. Missing packages will be installed without package removals; dependencies may still be updated. Caddy and PHP-FPM will be reloaded.\n\n' >&3
  fi
  printf 'Install on %s %s:\n  Panel: https://%s\n  API:   https://%s\n  Platform mode: %s\n  Code:  %s\n  Database: namingo_api (local MariaDB)\n  Administrator: %s (%s)\n\n%s\nExisting Caddy sites are preserved.\nProceed with the installation? [y/N]: ' \
    "$ID" "$VERSION_ID" "$panel_host" "$api_host" "$platform_mode" "$APP_DIR" "$admin_name" "$currency" "$tls_summary" >&3
  IFS= read -r answer <&3
  [[ $answer == [yY] || $answer == [yY][eE][sS] ]] || fail 'Installation cancelled; no changes made.'

  umask 077
  local work
  work=$(mktemp -d)
  # Expand the temporary path now; the EXIT trap runs after main's locals expire.
  # shellcheck disable=SC2064
  trap "$(printf 'rm -rf -- %q' "$work")" EXIT
  trap 'printf "Installation failed near line %s. Review the error above; existing secrets were not replaced.\\n" "$LINENO" >&2' ERR
  export DEBIAN_FRONTEND=noninteractive
  # Existing registrar hosts already have Surý/Caddy repositories, potentially
  # with different Signed-By paths. Do not write or replace those in shared mode.
  local -a apt_options=()
  if [[ $shared == 1 ]]; then
    shared_host_preflight
    shared_caddy_preflight "$api_host" "$panel_host"
    apt_options=(--no-upgrade --no-remove)
    log 'Installing missing packages using existing repositories'
  else
    log 'Installing system packages and configuring package repositories'
  fi
  apt-get update
  apt-get install -y "${apt_options[@]}" ca-certificates curl gnupg unzip git rsync acl openssl debian-keyring debian-archive-keyring apt-transport-https
  if [[ $shared == 0 ]]; then
    curl -fsSL --retry 3 https://packages.sury.org/debsuryorg-archive-keyring.deb -o "$work/sury-keyring.deb"
    dpkg -i "$work/sury-keyring.deb"
    printf 'deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ %s main\n' "$codename" >/etc/apt/sources.list.d/namingo-php.list
    chmod 0644 /etc/apt/sources.list.d/namingo-php.list
    curl -fsSL --retry 3 https://dl.cloudsmith.io/public/caddy/stable/gpg.key -o "$work/caddy.key"
    gpg --batch --yes --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg "$work/caddy.key"
    curl -fsSL --retry 3 https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt -o /etc/apt/sources.list.d/caddy-stable.list
    chmod 0644 /usr/share/keyrings/caddy-stable-archive-keyring.gpg /etc/apt/sources.list.d/caddy-stable.list
    apt-get update
  fi
  apt-get install -y "${apt_options[@]}" composer mariadb-client mariadb-server caddy cron fonts-dejavu-core logrotate \
    php8.5-cli php8.5-common php8.5-fpm php8.5-curl php8.5-mbstring php8.5-mysql \
    php8.5-gmp php8.5-intl php8.5-swoole php8.5-xml php8.5-zip
  php8.5 -r 'foreach (["curl","intl","openssl","pdo_mysql","mbstring","SimpleXML","sodium","swoole","xmlwriter"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"Missing extension: $e\n"); exit(1); } }'
  systemctl enable --now mariadb
  check_database_available
  if [[ $shared == 1 ]]; then check_api_port; fi

  log 'Installing Namingo and PHP dependencies'
  id namingo-api &>/dev/null || useradd --system --user-group --home-dir /var/lib/namingo-api --create-home --shell /usr/sbin/nologin namingo-api
  id namingo-panel &>/dev/null || useradd --system --no-create-home --home-dir /var/lib/namingo-api --gid namingo-api --shell /usr/sbin/nologin namingo-panel
  install -d -o root -g namingo-api -m 0750 "$APP_DIR"
  if [[ $(realpath "$SOURCE_ROOT") != $(realpath "$APP_DIR") ]]; then
    rsync -a --exclude='/.git' --exclude='/.env' --exclude='/vendor' "$SOURCE_ROOT/" "$APP_DIR/"
  fi
  (
    cd "$APP_DIR"
    COMPOSER_ALLOW_SUPERUSER=1 php8.5 /usr/bin/composer install --no-dev --classmap-authoritative --no-interaction
  )
  log 'Configuring the database and application'
  local master_key db_password admin_uuid
  master_key=$(php8.5 "$APP_DIR/bin/manage.php" key:generate)
  db_password=$(openssl rand -hex 32)
  render_env "$master_key" "$db_password" "$panel_host" "$platform_mode" >"$APP_DIR/.env"
  db_root <<SQL
CREATE DATABASE namingo_api CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'namingo_api'@'127.0.0.1' IDENTIFIED BY '$db_password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW ON namingo_api.* TO 'namingo_api'@'127.0.0.1';
GRANT CREATE, DROP ON namingo_api.one_registration_feed TO 'namingo_api'@'127.0.0.1';
SQL
  unset db_password master_key
  chown -R root:namingo-api "$APP_DIR"
  find "$APP_DIR" -type d -exec chmod 0750 {} +
  find "$APP_DIR" -type f -exec chmod 0640 {} +
  chmod 0750 "$APP_DIR"/bin/*.php "$APP_DIR"/deploy/*.sh
  install -d -o namingo-api -g namingo-api -m 0750 /var/lib/namingo-api
  install -d -o namingo-panel -g namingo-api -m 0700 /var/lib/namingo-api/panel-sessions
  install -d -o namingo-api -g namingo-api -m 0750 /var/lib/namingo-api/data /var/lib/namingo-api/data/invoices
  touch /var/log/namingo-invoicing.log
  chown namingo-api:namingo-api /var/log/namingo-invoicing.log
  chmod 0640 /var/log/namingo-invoicing.log
  install -o root -g root -m 0644 "$APP_DIR/deploy/namingo-reseller-invoicing.cron" /etc/cron.d/namingo-reseller-invoicing
  install -o root -g root -m 0644 "$APP_DIR/deploy/namingo-reseller-invoicing.logrotate" /etc/logrotate.d/namingo-reseller-invoicing
  touch /var/log/namingo-renewals.log
  chown namingo-api:namingo-api /var/log/namingo-renewals.log
  chmod 0640 /var/log/namingo-renewals.log
  install -o root -g root -m 0644 "$APP_DIR/deploy/namingo-reseller-renewals.cron" /etc/cron.d/namingo-reseller-renewals
  install -o root -g root -m 0644 "$APP_DIR/deploy/namingo-reseller-renewals.logrotate" /etc/logrotate.d/namingo-reseller-renewals
  install -o root -g root -m 0644 "$APP_DIR/deploy/namingo-reseller-support.cron" /etc/cron.d/namingo-reseller-support
  systemctl enable --now cron
  manage migrate
  db_root <<'SQL'
REVOKE CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW ON namingo_api.* FROM 'namingo_api'@'127.0.0.1';
REVOKE CREATE, DROP ON namingo_api.one_registration_feed FROM 'namingo_api'@'127.0.0.1';
SQL
  section "Namingo ${platform_mode^} Admin Password"
  printf 'Set the administrator password (shared API/panel login).\n\n' >&3
  # The installer opts into retrying invalid interactive passwords; other CLI calls are unchanged.
  admin_uuid=$(manage user:create "$admin_name" "$currency" --installer <&3)
  manage user:role "$admin_uuid" 0

  log 'Configuring PHP-FPM, Caddy and Namingo services'
  # Caddy can traverse to and read only public files, never .env or application code.
  setfacl -m u:caddy:--x "$APP_DIR" "$APP_DIR/panel"
  setfacl -R -m u:caddy:rX "$APP_DIR/panel/public"
  render_fpm >/etc/php/8.5/fpm/pool.d/namingo-reseller.conf
  chmod 0644 /etc/php/8.5/fpm/pool.d/namingo-reseller.conf
  php-fpm8.5 -t
  install -m 0644 "$APP_DIR/deploy/namingo-reseller-api.service" /etc/systemd/system/namingo-reseller-api.service
  if [[ $shared == 0 ]]; then
    install -d -m 0755 /etc/caddy/sites
    render_caddy "$api_host" "$panel_host" "$dev" >/etc/caddy/sites/namingo-reseller.caddy
    chmod 0644 /etc/caddy/sites/namingo-reseller.caddy
    cp -aL /etc/caddy/Caddyfile "/etc/caddy/Caddyfile.before-namingo-$(date +%Y%m%d%H%M%S)"
    printf '\nimport /etc/caddy/sites/namingo-reseller.caddy\n' >>/etc/caddy/Caddyfile
    caddy fmt --overwrite /etc/caddy/sites/namingo-reseller.caddy
    caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
  fi
  systemctl daemon-reload
  systemctl enable --now namingo-reseller-api
  systemctl enable php8.5-fpm caddy
  if [[ $shared == 1 ]]; then
    systemctl reload php8.5-fpm
    shared_caddy_preflight "$api_host" "$panel_host"
    install_shared_caddy "$api_host" "$panel_host" "$dev"
  else
    systemctl restart php8.5-fpm
    systemctl restart caddy
  fi
  for service in mariadb namingo-reseller-api php8.5-fpm caddy; do
    systemctl is-active --quiet "$service" || fail "$service is not running; check its journal."
  done
  curl -fsS --retry 20 --retry-delay 2 --retry-all-errors --max-time 5 http://127.0.0.1:9501/readyz -o "$work/ready.json"
  php8.5 -r '$r=json_decode(file_get_contents($argv[1]),true); exit(($r["data"]["status"]??null)==="ready"?0:1);' "$work/ready.json"
  local -a ca_args=()
  if [[ $dev == 1 ]]; then
    # Caddy creates the root when the internal issuer starts.
    local attempt
    for ((attempt=0; attempt<30; attempt++)); do
      [[ -s $CADDY_LOCAL_CA ]] && break
      sleep 2
    done
    [[ -s $CADDY_LOCAL_CA ]] || fail "Caddy's lab CA certificate is missing at $CADDY_LOCAL_CA. Check journalctl -u caddy."
    ca_args=(--cacert "$CADDY_LOCAL_CA")
  fi
  log 'Waiting for Caddy HTTPS certificates and checking both hostnames...'
  curl -fsS --retry 30 --retry-delay 2 --retry-all-errors --max-time 10 \
    "${ca_args[@]}" --noproxy "$api_host" --resolve "$api_host:443:127.0.0.1" "https://$api_host/readyz" -o "$work/api.json" \
    || fail 'API HTTPS is not ready. Check DNS/firewalls and journalctl -u caddy; services and credentials were retained.'
  php8.5 -r '$r=json_decode(file_get_contents($argv[1]),true); exit(($r["data"]["status"]??null)==="ready"?0:1);' "$work/api.json"
  curl -fsS --retry 30 --retry-delay 2 --retry-all-errors --max-time 10 \
    "${ca_args[@]}" --noproxy "$panel_host" --resolve "$panel_host:443:127.0.0.1" "https://$panel_host/login" -o /dev/null \
    || fail 'Panel HTTPS is not ready. Check journalctl -u caddy -u php8.5-fpm; services and credentials were retained.'
  printf '\n==================================================\n Namingo %s installation complete\n==================================================\n\n' "${platform_mode^}"
  printf 'Panel:              https://%s/login\nAPI:                https://%s\nAdmin user:         %s\nAdministrator UUID: %s\nDatabase:           namingo_api (local MariaDB)\nDB settings:        %s/.env\nPlatform mode:      %s\n' \
    "$panel_host" "$api_host" "$admin_name" "$admin_uuid" "$APP_DIR" "$platform_mode"
  printf '\nNext steps:\n\n1. Log in to the panel at https://%s/login.\n2. Back up %s/.env and MariaDB separately.\n3. Add registry credentials, TLD permissions and prices before provisioning.\n4. Configure issuer/SMTP and company VAT profiles, then enable monthly invoicing in .env.\n' \
    "$panel_host" "$APP_DIR"
  if [[ $dev == 1 ]]; then
    printf '\nPrivate lab HTTPS: trust this public CA certificate on each lab client:\n  %s\n' "$CADDY_LOCAL_CA"
  fi
}

# Self-contained entry point: process substitution has no adjacent repository files.
# Keep this parent alive so its EXIT trap removes temporary source after the child finishes.
bootstrap_require_root() { [[ $EUID -eq 0 ]] || fail 'Run this install as root.'; }

bootstrap() (
  if [[ ${1:-} == --help || ${1:-} == -h ]]; then
    printf 'Usage: sudo bash deploy/install.sh [local] [--dev] [--registrar] [--shared]\n--shared installs alongside existing Caddy, MariaDB and PHP 8.5 services.\n--registrar selects registrar mode without asking.\n--dev uses Caddy internal HTTPS for private hostnames.\nDownloads current main, or uses reseller-main.zip beside this script with local. Temporary source is removed afterward.\n'
    exit 0
  fi
  local use_archive=0 arg
  local -a dev_args=() registrar_args=() shared_args=()
  for arg in "$@"; do
    case $arg in
      local) [[ $use_archive == 0 ]] || fail 'Duplicate local argument.'; use_archive=1 ;;
      --dev) [[ ${#dev_args[@]} == 0 ]] || fail 'Duplicate --dev argument.'; dev_args=(--dev) ;;
      --shared) [[ ${#shared_args[@]} == 0 ]] || fail 'Duplicate --shared argument.'; shared_args=(--shared) ;;
      --registrar) [[ ${#registrar_args[@]} == 0 ]] || fail 'Duplicate --registrar argument.'; registrar_args=(--registrar) ;;
      *) fail 'Unknown argument. Use --help.' ;;
    esac
  done
  bootstrap_require_root
  confirm_license
  if [[ $use_archive == 1 ]]; then
    [[ -f ${BASH_SOURCE[0]} ]] || fail 'Local mode requires a saved script file beside reseller-main.zip.'
    archive_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
    archive=$archive_dir/reseller-main.zip
    [[ -f $archive ]] || fail "Local archive not found: $archive"
    if ! command -v unzip >/dev/null; then
      [[ ${#shared_args[@]} == 0 ]] || fail 'Install Unzip before using shared local mode.'
      command -v apt-get >/dev/null || fail 'Install Unzip before using local mode.'
      apt-get update
      DEBIAN_FRONTEND=noninteractive apt-get install -y unzip
    fi
  elif ! command -v git >/dev/null || [[ ! -s /etc/ssl/certs/ca-certificates.crt ]]; then
    [[ ${#shared_args[@]} == 0 ]] || fail 'Install Git and CA certificates before using shared mode.'
    command -v apt-get >/dev/null || fail 'Install Git and CA certificates before running this script.'
    apt-get update
    DEBIAN_FRONTEND=noninteractive apt-get install -y git ca-certificates
  fi
  umask 077
  bootstrap_dir=$(mktemp -d "${TMPDIR:-/tmp}/namingo-reseller-install.XXXXXX")
  trap 'rm -rf -- "$bootstrap_dir"' EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  if [[ $use_archive == 1 ]]; then
    unzip -q "$archive" -d "$bootstrap_dir"
    checkout=$bootstrap_dir/reseller-main
  else
    git clone --depth 1 --single-branch --branch main https://github.com/getnamingo/reseller.git "$bootstrap_dir/source"
    checkout=$bootstrap_dir/source
  fi
  [[ -f $checkout/deploy/install.sh && -f $checkout/composer.lock ]] \
    || fail 'Source is incomplete; local ZIPs must contain reseller-main/deploy/install.sh and reseller-main/composer.lock.'
  bash "$checkout/deploy/install.sh" --from-checkout --license-accepted "${dev_args[@]}" "${registrar_args[@]}" "${shared_args[@]}"
)

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
  if [[ ${1:-} == --from-checkout ]]; then
    shift
    main "$@"
  else
    bootstrap "$@"
  fi
fi
