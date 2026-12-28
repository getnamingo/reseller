#!/usr/bin/env bash
# Pure installer helpers; no packages, database, accounts or services are modified.
set -euo pipefail
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
# shellcheck disable=SC1091
source "$root/deploy/install.sh"
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
checks=0
check() { "$@" || { printf 'FAIL: %s\n' "$*" >&2; exit 1; }; checks=$((checks + 1)); }
check test "$(os_codename ubuntu 26.04)" = resolute
check test "$(os_codename debian 13)" = trixie
for os in 'ubuntu 24.04' 'debian 12' 'fedora 43'; do
  read -r name version <<<"$os"
  if os_codename "$name" "$version" >/dev/null; then echo 'Unsupported OS accepted' >&2; exit 1; fi
  checks=$((checks + 1))
done
for host in panel.example.com api.example.com example.com xn--e1afmkfd.xn--p1ai a.b; do check valid_hostname "$host"; done
for host in '' localhost 127.0.0.1 '*.example.com' 'https://panel.example.com' 'example.com:443' 'example.com/path' \
  '.example.com' 'example.com.' 'a..example.com' '-a.example.com' 'a-.example.com' 'example.com{bad}' 'a b.example.com'; do
  if valid_hostname "$host"; then printf 'Invalid hostname accepted: %s\n' "$host" >&2; exit 1; fi
  checks=$((checks + 1))
done
long_label=$(printf '%064d' 0)
if valid_hostname "$long_label.example.com"; then echo 'Oversized DNS label accepted' >&2; exit 1; fi
checks=$((checks + 1))
render_env 'base64:TEST_KEY' 'test-db-password' panel.example.test >"$work/app.env"
check grep -Fxq 'APP_MASTER_KEY=base64:TEST_KEY' "$work/app.env"
check grep -Fxq 'DB_PASSWORD=test-db-password' "$work/app.env"
check grep -Fxq 'PANEL_ORIGIN=https://panel.example.test' "$work/app.env"
check grep -Fxq 'APP_ENV=production' "$work/app.env"
check grep -Fxq 'PANEL_RESELLER_AUTO_ASSIGN=false' "$work/app.env"
check grep -Fxq 'PANEL_REGISTRATION_CURRENCY=EUR' "$work/app.env"
check grep -Fxq 'PLATFORM_MODE=reseller' "$work/app.env"
render_env 'base64:TEST_KEY' 'test-db-password' panel.example.test registrar >"$work/registrar.env"
check grep -Fxq 'PLATFORM_MODE=registrar' "$work/registrar.env"
check grep -Fxq 'API_HOST=127.0.0.1' "$work/app.env"
check grep -Fxq 'API_TRUSTED_PROXIES=127.0.0.1' "$work/app.env"
check grep -Fxq 'PANEL_API_URL=http://127.0.0.1:9501' "$work/app.env"
check grep -Fxq 'PANEL_SESSION_DIR=/var/lib/namingo-api/panel-sessions' "$work/app.env"
render_fpm >"$work/pool.conf"
check grep -Fxq 'user = namingo-panel' "$work/pool.conf"
check grep -Fxq 'listen.owner = caddy' "$work/pool.conf"
check grep -Fxq 'listen.mode = 0660' "$work/pool.conf"
render_caddy api.example.test panel.example.test >"$work/Caddyfile"
check grep -Fq 'api.example.test {' "$work/Caddyfile"
check grep -Fq 'panel.example.test {' "$work/Caddyfile"
check grep -Fq 'reverse_proxy 127.0.0.1:9501' "$work/Caddyfile"
check grep -Fq 'header_up X-Forwarded-For {remote_host}' "$work/Caddyfile"
check grep -Fq 'root * /opt/namingo-reseller-api/panel/public' "$work/Caddyfile"
check grep -Fq 'php_fastcgi unix//run/php/namingo-reseller.sock' "$work/Caddyfile"
check grep -Fq 'env HTTPS on' "$work/Caddyfile"
check test "$(grep -c 'tls internal' "$work/Caddyfile" || true)" = 0
check valid_hostname panel 1
check valid_hostname api.lab.test 1
for host in '' 127.0.0.1 '*.lab.test' 'panel:443' 'a..lab' '-panel' 'panel-' '.lab'; do
  check test "$(valid_hostname "$host" 1 && echo accepted || echo rejected)" = rejected
done
render_caddy api.lab.test panel 1 >"$work/Caddyfile.dev"
check test "$(grep -Fc 'tls internal' "$work/Caddyfile.dev")" = 2
check grep -Fxq 'api.lab.test {' "$work/Caddyfile.dev"
check grep -Fxq 'panel {' "$work/Caddyfile.dev"
check grep -Fxq '        env HTTPS on' "$work/Caddyfile.dev"
check test "$(choose_platform_mode 1)" = registrar
# Prompts use a read/write terminal (fd 3), so exercise them through a pseudo-TTY.
if command -v script >/dev/null && command -v timeout >/dev/null; then
  export INSTALLER_TEST_PATH="$root/deploy/install.sh"
  export INSTALLER_TEST_COMMAND='source "$INSTALLER_TEST_PATH"; exec 3<>/dev/tty;
    printf "\nUSERNAME=[%s]\n" "$(ask_admin_name)";
    printf "\nCURRENCY=[%s]\n" "$(ask_currency)";
    printf "\nUSERNAME=[%s]\n" "$(ask_admin_name)";
    printf "\nCURRENCY=[%s]\n" "$(ask_currency)";
    printf "\nMODE=[%s]\n" "$(choose_platform_mode 0)"'
  prompt_output=$(printf '!\nAdmin.test\ninvalid\nusd\n\n\nunknown\nregistrar\n' | timeout 10 script -qec 'bash -euc "$INSTALLER_TEST_COMMAND"' /dev/null)
  check grep -Fq 'Username must contain 3-64 safe ASCII characters. Please try again.' <<< "$prompt_output"
  check grep -Fq 'Currency must be a three-letter code. Please try again.' <<< "$prompt_output"
  check grep -Fq 'USERNAME=[Admin.test]' <<< "$prompt_output"
  check grep -Fq 'CURRENCY=[USD]' <<< "$prompt_output"
  check grep -Fq 'USERNAME=[administrator]' <<< "$prompt_output"
  check grep -Fq 'CURRENCY=[EUR]' <<< "$prompt_output"
  check grep -Fq 'MODE=[registrar]' <<< "$prompt_output"
  unset INSTALLER_TEST_PATH INSTALLER_TEST_COMMAND
else
  echo 'SKIP: interactive prompt checks (script and timeout required)'
fi
check test "$(bash "$root/deploy/install.sh" --help | head -n 1)" = 'Usage: sudo bash deploy/install.sh [local] [--dev] [--registrar] [--shared]'
check bash -n "$root/deploy/install.sh"
# Test shared-mode preflight helpers without touching the actual host.
(
  ss() { if [[ $* == *:80* ]]; then printf 'LISTEN 0 128 *:443 *:* users:(("caddy",pid=10,fd=5))\n'; fi; }
  check_api_port
  check_shared_web_ports
  db_root() { printf '0\n'; }
  check_database_available
)
checks=$((checks + 3))
for conflict in port web-port netlink database account sql; do
  if (
    ss() {
      case $conflict in
        port) printf 'LISTEN 0 128 127.0.0.1:9501 0.0.0.0:*\n' ;;
        web-port) if [[ $* == *:80* ]]; then printf 'LISTEN 0 128 *:443 *:* users:(("nginx",pid=10,fd=5))\n'; fi ;;
        netlink) printf 'Cannot inspect sockets\n' >&2 ;;
      esac
    }
    db_root() {
      case $conflict:$* in
        sql:*) return 1 ;;
        database:*SCHEMATA*|account:*mysql.user*) printf '1\n' ;;
        *) printf '0\n' ;;
      esac
    }
    check_api_port
    check_shared_web_ports
    check_database_available
  ) >"$work/conflict" 2>&1; then
    echo "Shared preflight accepted $conflict" >&2; exit 1
  fi
  checks=$((checks + 1))
done
php_test_bin=$(command -v php8.5 || command -v php || true)
if [[ -n $php_test_bin ]]; then
  php8.5() { "$php_test_bin" "$@"; }
  printf '%s\n' '{"apps":{"http":{"servers":{"srv0":{"routes":[{"match":[{"host":["registrar.example.com","*.reserved.example"]}]}]}}}}}' >"$work/caddy.json"
  cp "$work/caddy.json" "$work/live.json"
  check check_caddy_hosts "$work/caddy.json" "$work/live.json" api.example.com panel.example.com
  for host in REGISTRAR.example.com foo.reserved.example; do
    if check_caddy_hosts "$work/caddy.json" "$work/live.json" "$host" panel.example.com >"$work/conflict" 2>&1; then
      echo "Shared preflight accepted conflicting hostname $host" >&2; exit 1
    fi
    check grep -Fq 'Caddy hostname conflict' "$work/conflict"
  done
  printf '%s\n' '{"apps":{}}' >"$work/live.json"
  if check_caddy_hosts "$work/caddy.json" "$work/live.json" api.example.com panel.example.com >"$work/conflict" 2>&1; then
    echo 'Shared preflight accepted different live Caddy configuration' >&2; exit 1
  fi
  check grep -Fq 'Active Caddy configuration differs' "$work/conflict"
  unset -f php8.5
else
  echo 'SKIP: Caddy hostname and live-config checks (PHP CLI required)'
fi

check grep -Fxq 'INVOICING_ENABLED=0' "$work/app.env"
check grep -Fxq 'DATA_DIRECTORY=/var/lib/namingo-api/data' "$work/app.env"
check grep -Fq '15 4 2 * * namingo-api /usr/bin/flock' "$root/deploy/namingo-reseller-invoicing.cron"
check grep -Fq '* * * * * namingo-api /usr/bin/flock -n /var/lib/namingo-api/data/purchase-invoicing.lock' "$root/deploy/namingo-reseller-invoicing.cron"
check grep -Fq '/bin/invoicing.php --purchases' "$root/deploy/namingo-reseller-invoicing.cron"
check grep -Fq '/usr/bin/flock -n /var/lib/namingo-api/data/invoicing.lock' "$root/deploy/namingo-reseller-invoicing.cron"
check grep -Fq '/bin/invoicing.php' "$root/deploy/namingo-reseller-invoicing.cron"
check grep -Fq '20 * * * * namingo-api /usr/bin/php8.5' "$root/deploy/namingo-reseller-renewals.cron"
check grep -Fq '/bin/renewals.php >> /var/log/namingo-renewals.log' "$root/deploy/namingo-reseller-renewals.cron"
check grep -Fq '/etc/cron.d/namingo-reseller-renewals' "$root/deploy/install.sh"
check grep -Fq '/etc/cron.d/namingo-reseller-support' "$root/deploy/install.sh"
check grep -Fq '/bin/manage.php support:notify' "$root/deploy/namingo-reseller-support.cron"
if [[ -n ${CADDY_BIN:-} ]]; then
  "$CADDY_BIN" fmt --overwrite "$work/Caddyfile"
  check "$CADDY_BIN" validate --config "$work/Caddyfile" --adapter caddyfile
  check "$CADDY_BIN" validate --config "$work/Caddyfile.dev" --adapter caddyfile
else
  echo 'SKIP: native Caddy validation (set CADDY_BIN to a Caddy binary)'
fi
if [[ -n ${FPM_BIN:-} ]]; then
  # Validate directives with the local test user; deployment uses dedicated system users.
  test_user=$(id -un); test_group=$(id -gn)
  if [[ $EUID -eq 0 ]]; then test_user=nobody; test_group=$(id -gn nobody); fi
  sed -e "s/^user = .*/user = $test_user/" -e "s/^group = .*/group = $test_group/" \
    -e "s/^listen.owner = .*/listen.owner = $test_user/" -e "s/^listen.group = .*/listen.group = $test_group/" \
    "$work/pool.conf" >"$work/local-pool.conf"
  printf '[global]\nerror_log = %s/fpm.log\ninclude = %s/local-pool.conf\n' "$work" "$work" >"$work/fpm.conf"
  check "$FPM_BIN" -n -y "$work/fpm.conf" -t
else
  echo 'SKIP: native PHP-FPM validation (set FPM_BIN to a PHP-FPM binary)'
fi
printf 'PASS: %s installer assertions\n' "$checks"
