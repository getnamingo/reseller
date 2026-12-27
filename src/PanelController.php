<?php

/*
 * Namingo Reseller
 *
 * Copyright (c) 2026 Terbora Ltd.
 *
 * Licensed under the PolyForm Noncommercial License 1.0.0.
 * Commercial use requires separate written authorization.
 * For licensing inquiries, contact hello@terbora.com.
 *
 * See the LICENSE file distributed with this software
 * for the full license terms.
 *
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

declare(strict_types=1);

namespace Namingo\ResellerApi;

use Closure;
use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Throwable;

final class PanelController
{
    private ?array $user = null;
    private string $requestPath = '/';
    private readonly array $labels;
    private readonly PanelAccounts $accounts;
    private readonly PanelSecurity $security;
    private readonly PanelPasskeys $passkeys;
    private const ACCOUNT_PAGES = [
        '/register' => 'register',
        '/verify-email' => 'verify-email',
        '/forgot-password' => 'forgot-password',
        '/reset-password' => 'reset-password',
        '/account/recovery-email' => 'recovery-email',
        '/confirm-recovery-email' => 'confirm-recovery-email',
    ];
    private const SECTIONS = [
        'resellers' => ['user.create', 'user.update', 'user.password', 'user.status', 'user.role', 'tokens.revoke'],
        'registries' => ['registry.save', 'registry.status', 'registry.access', 'tld.save'],
        'tlds' => ['tld.save', 'tld.access', 'tld.delete', 'tld.unassign'],
        'prices' => ['price.set', 'price.batch', 'price.delete', 'price.group_update', 'price.group_delete'],
        'deposits' => ['deposit.approve', 'deposit.reject'],
        'jobs' => ['job.resolve', 'job.mark_unknown'],
        'ownership' => ['object.assign'],
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly Twig $view,
        private readonly PanelApi $api,
        ?Closure $sendAccountEmail = null,
    ) {
        $this->labels = PanelLabels::messages();
        $this->accounts = new PanelAccounts($pdo, $sendAccountEmail);
        $this->security = new PanelSecurity($pdo);
        $this->passkeys = new PanelPasskeys($pdo, $this->security);
    }

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $path = $this->requestPath = $request->getUri()->getPath();
        $method = $request->getMethod();
        if ($path === '/payments/stripe/webhook') {
            return $this->stripeWebhook($request, $response);
        }
        $input = $request->getParsedBody();
        $input = is_array($input) ? $input : [];
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
        $this->user = null;
        $accountPage = self::ACCOUNT_PAGES[$path] ?? null;
        if ($accountPage !== null || $path === '/validation' || str_starts_with($path, '/account/security') || $path === '/login' || str_starts_with($path, '/login/passkey/')) {
            // Strip token-bearing URLs from referrers while preserving the Origin header on form posts.
            $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'strict-origin');
        }
        if ($path === '/validation') {
            $response = $response->withHeader('X-Robots-Tag', 'noindex, nofollow');
        } elseif ($path === '/contact') {
            $response = $response->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Cache-Control', 'no-store');
        }
        try {
            if (!in_array($method, ['GET', 'POST'], true)) {
                throw new ApiException(405, 'method_not_allowed', 'Use GET or POST.');
            }
            if ($request->getBody()->getSize() > Config::int('API_MAX_BODY_BYTES', 262144)) {
                throw new ApiException(413, 'body_too_large', 'The submitted form is too large.');
            }
            if ($method === 'POST') {
                PanelSession::csrf($input['csrf'] ?? null, $request->getHeaderLine('Origin'));
            }
            $this->user = PanelSession::user($this->pdo);
            unset($input['_approved']);
            if ($method === 'POST' && isset($input['confirm_premium']) && $this->user) {
                $pending = $_SESSION['premium'] ?? null;
                if (!$pending || $pending['id'] !== $input['confirm_premium'] || $pending['path'] !== $path
                    || $pending['user'] !== $this->user['id'] || $pending['expires'] < time()) {
                    throw new ApiException(409, 'quote_expired', 'Request a fresh premium price.');
                }
                [$nonce, $cipher] = $pending['request'];
                $input = json_decode(Crypto::decrypt($nonce, $cipher, 'premium:' . $pending['id']), true, 32, JSON_THROW_ON_ERROR);
            }
            if ($path === '/validation') {
                return $this->registrationValidation($request, $response, $input, $ip);
            }
            if ($path === '/tmch' && $method === 'GET') {
                return $this->tmchPage($request, $response);
            }
            if ($path === '/whois') {
                return $this->registrationLookup($request, $response->withHeader('Cache-Control', 'no-store'), $input, $ip);
            }
            if ($path === '/contact') {
                return $this->registrantContact($request, $response, $input, $ip);
            }
            if (in_array($path, ['/search', '/pricing', '/cart'], true)) {
                return $this->storefront($request, $response->withHeader('Cache-Control', 'private, no-store'), $input, $ip);
            }
            if ($path === '/' && $method === 'GET' && $this->user === null && Storefront::enabled($this->pdo)) {
                return $this->redirect($response, '/search');
            }
            if (in_array($path, ['/terms', '/privacy'], true)) {
                if ($method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'This page is read-only.');
                }
                $policy = ltrim($path, '/');
                return $this->render($response->withHeader('Cache-Control', 'no-cache'), 'legal.twig', [
                    'title' => $policy === 'terms' ? 'Terms of service' : 'Privacy policy',
                    'document' => $this->policyTemplate($policy),
                ]);
            }
            if ($accountPage !== null) {
                if ($accountPage === 'recovery-email' && $this->user === null) {
                    return $this->redirect($response, '/login');
                }
                if (in_array($accountPage, ['register', 'forgot-password'], true) && $this->user !== null) {
                    return $this->redirect($response, '/');
                }
                return $this->accountAccess($request, $response, $accountPage, $input, $ip);
            }
            if (preg_match('#^/(login/passkey|account/security/(?:passkey|confirm))/(options|verify)$#D', $path, $match)) {
                return $this->passkeyAction($request, $response, $method, $match[1], $match[2], $input, $ip);
            }
            if ($path === '/login') {
                if ($this->user !== null) {
                    return $this->redirect($response, $this->loginDestination($request));
                }
                if ($method === 'POST') {
                    if (!is_string($input['username'] ?? null) || !is_string($input['password'] ?? null)) {
                        throw new ApiException(422, 'invalid_login', 'Enter your username and password.');
                    }
                    PanelSession::login(Auth::login($this->pdo, $input['username'], $input['password'], $ip, $input['totp'] ?? null));
                    return $this->redirect($response, $this->loginDestination($request));
                }
                return $this->render($response, 'login.twig', ['title' => 'Sign in', 'passkeys_available' => PanelPasskeys::available(),
                    'storefront_enabled' => Storefront::enabled($this->pdo)]);
            }
            if ($this->user === null) {
                return $this->redirect($response, '/login');
            }
            if ($path === '/account' && $method === 'POST') {
                if (array_key_exists('renewal_reminders', $input)) {
                    DomainRenewals::setReminderPreference($this->pdo, $this->user, $input['renewal_reminders'], $ip);
                    $_SESSION['flash'] = 'Renewal reminder preference saved.';
                } else {
                    DomainRenewals::setAccountPreference($this->pdo, $this->user, $input['auto_renew'] ?? null, $ip);
                    $_SESSION['flash'] = 'Automatic renewal preference saved.';
                }
                return $this->redirect($response, '/account');
            }
            if ($path === '/account/security') {
                return $this->securityPage($response, $method, $input, $ip);
            }
            if ($path === '/logout' && $method === 'POST') {
                Auth::revoke($this->pdo, $this->user['token_id']);
                PanelSession::clear();
                return $this->redirect($response, '/login');
            }
            if ($path === '/wallet/checkout' && $method === 'POST') {
                $service = Payments::stripe($this->pdo);
                $payment = $service->startDeposit($this->user, $input['reference'] ?? null, $input['amount'] ?? null);
                return $this->openCheckout($response, $service, $payment, '/payments/' . $payment['id']);
            }
            if (preg_match('#^/payments/([a-f0-9-]{36})$#D', $path, $match)) {
                return $this->paymentPage($request, $response, $match[1], $input);
            }
            if ($path === '/orders') {
                if ($method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'This page is read-only.');
                }
                return $this->render($response, 'orders.twig', ['title' => 'Domain orders',
                    'orders' => Domains::orders($this->pdo, $this->user['id'])]);
            }
            if (preg_match('#^/orders/([a-f0-9-]{36})$#D', $path, $match)) {
                return $this->orderPage($request, $response, $match[1], $input);
            }
            if (preg_match('#^(/admin)?/support(?:/([a-f0-9-]{36}))?$#D', $path, $match)) {
                $admin = ($match[1] ?? '') === '/admin';
                if ($admin && (int) $this->user['role'] !== 0) {
                    throw new ApiException(403, 'admin_required', 'Administrator access is required.');
                }
                return $this->support($request, $response->withHeader('Cache-Control', 'private, no-store'),
                    $admin, $match[2] ?? null, $input, $ip);
            }
            if (preg_match('#^/dns(?:/([a-f0-9-]{36})/([a-z0-9.-]+))?$#D', $path, $match)) {
                return $this->dns($request, $response->withHeader('Cache-Control', 'private, no-store'),
                    $match[1] ?? null, $match[2] ?? null, $input, $ip);
            }
            if ($path === '/account/billing') {
                $registrar = Config::get('PLATFORM_MODE') === 'registrar';
                if ($method === 'POST') {
                    BillingProfile::saveCustomer($this->pdo, $this->user['id'], $input, $registrar);
                    Audit::record($this->pdo,$this->user['id'],'billing.profile_updated','reseller',$this->user['id'],$ip,[]);
                    $_SESSION['flash'] = 'Billing details saved. Issued invoices retain their original details.';
                    return $this->redirect($response, '/account/billing');
                }
                $account = PanelData::rows($this->pdo, 'SELECT * FROM resellers WHERE id = ?', [$this->user['id']])[0];
                $type = $request->getQueryParams()['type'] ?? $account['billing_type'];
                $type = $registrar && $type === 'individual' ? 'individual' : 'company';
                return $this->render($response->withHeader('Cache-Control', 'private, no-store'), 'billing.twig', [
                    'title' => 'Billing details', 'account' => $account, 'registrar' => $registrar, 'billing_type' => $type,
                ]);
            }
            if (preg_match('#^(/admin)?/invoices(?:/([a-f0-9-]{36})(/pdf)?)?$#D', $path, $match)) {
                $admin = ($match[1] ?? '') === '/admin';
                if ($admin && (int)$this->user['role'] !== 0) { throw new ApiException(403, 'admin_required', 'Administrator access is required.'); }
                return $this->invoices($request, $response, $admin, $match[2] ?? null, !empty($match[3]), $input, $ip);
            }
            if (in_array($path, ['/transfers', '/admin/transfers'], true)) {
                $admin = $path === '/admin/transfers';
                if ($admin && (int) $this->user['role'] !== 0) { throw new ApiException(403, 'admin_required', 'Administrator access is required.'); }
                return $this->transfers($request, $response, $admin, $input, $ip);
            }
            if (preg_match('#^(/admin)?/contacts(?:/([a-f0-9-]{36}))?$#D', $path, $match)) {
                $admin = ($match[1] ?? '') === '/admin';
                if ($admin && (int) $this->user['role'] !== 0) { throw new ApiException(403, 'admin_required', 'Administrator access is required.'); }
                return $this->contacts($request, $response, $admin, $match[2] ?? null, $input, $ip);
            }
            if (preg_match('#^(/admin)?/domains/([a-f0-9-]{36})/([a-zA-Z0-9.-]+)/validation$#D', $path, $match)) {
                $admin = ($match[1] ?? '') === '/admin';
                if ($admin && (int)$this->user['role'] !== 0) {
                    throw new ApiException(403, 'admin_required', 'Administrator access is required.');
                }
                if ($method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'Use GET to view verification status.');
                }
                $actor = $admin ? $this->user : array_replace($this->user, ['role' => 1]);
                $domain = Domains::owned($this->pdo, $actor, $match[2], $match[3]);
                $status = ValidationEpp::status($this->pdo, $domain);
                if ($status === null) {
                    throw new ApiException(404, 'validation_unavailable', 'Registration contact verification is unavailable for this domain.');
                }
                return $this->render($response->withHeader('Cache-Control', 'private, no-store'), 'validation_status.twig', [
                    'title' => 'Registration contact verification',
                    'domain' => $domain['object_name'],
                    'domain_url' => substr($path, 0, -strlen('/validation')),
                    'validation' => $status,
                ]);
            }
            if (preg_match('#^(/admin)?/domains(?:/([a-f0-9-]{36})/([a-zA-Z0-9.-]+))?$#D', $path, $match)) {
                $admin = ($match[1] ?? '') === '/admin';
                if ($admin && (int) $this->user['role'] !== 0) { throw new ApiException(403, 'admin_required', 'Administrator access is required.'); }
                return $this->domains($request, $response, $admin, $match[2] ?? null, $match[3] ?? null, $input, $ip);
            }
            if (str_starts_with($path, '/admin/')) {
                if ((int) $this->user['role'] !== 0) {
                    throw new ApiException(403, 'admin_required', 'Administrator access is required.');
                }
                if ($path === '/admin/mosapi') {
                    $response = $response->withHeader('Cache-Control', 'private, no-store');
                    return $this->render($response, 'mosapi.twig', ['title' => 'ICANN MoSAPI Monitor',
                        'monitor' => (new MosapiMonitor($this->pdo))->data($method === 'POST')]);
                }
                if ($path === '/admin/tlds' && $method === 'GET') {
                    return $this->redirect($response, '/admin/registries');
                }
                if (preg_match('#^/admin/registries/([a-f0-9-]{36})(?:/(tlds|permissions))?$#D', $path, $match)) {
                    $registry = PanelData::rows($this->pdo, 'SELECT id, name, profile, enabled, signup_public FROM registries WHERE id = ?', [$match[1]])[0] ?? null;
                    if ($registry === null) { throw new ApiException(404, 'registry_not_found', 'Registry was not found.'); }
                    $view = $match[2] ?? 'edit';
                    if ($method === 'POST') {
                        $allowed = match ($view) {
                            'edit' => ['registry.save', 'registry.status', 'registry.public', 'registry.access'],
                            'tlds' => ['tld.save', 'tld.delete', 'tld.public', 'tld.tmch', 'tld.premiums'],
                            'permissions' => ['tld.access', 'tld.unassign'],
                        };
                        $action = $input['action'] ?? '';
                        if ($view === 'edit' && $action === 'registry.generate_ssl') {
                            $response->getBody()->write(Util::json(RegistryForm::generateSsl($input)));
                            return $response->withHeader('Content-Type','application/json')->withHeader('Cache-Control','private, no-store');
                        }
                        if (!in_array($action, $allowed, true)) { throw new ApiException(422, 'invalid_action', 'Choose an action offered on this registry page.'); }
                        if ($action === 'registry.save' && ($input['registry_fields'] ?? '') === '1') {
                            $input['config_json'] = Util::json(RegistryForm::config(DomainParams::text($input,'profile'),$input,$this->registryConfig($registry['id'])));
                        }
                        Admin::perform($this->pdo, $this->user['id'], $action, array_replace($input, ['registry_id' => $registry['id']]), $ip);
                        $_SESSION['flash'] = 'Registry settings saved.';
                        $page = $this->page($request);
                        return $this->redirect($response, $path . ($page > 1 ? '?page=' . $page : ''));
                    }
                    return $this->registryPage($response, $registry, $view, $this->page($request), $path);
                }
                if (preg_match('#^/admin/resellers/([a-f0-9-]{36})$#D', $path, $match)) {
                    $accounts = PanelData::rows($this->pdo, 'SELECT id, username, display_name, company, email, phone, address, country_code, company_number, vat_number, billing_email, billing_city, billing_postcode, invoice_tax_mode, invoice_vat_rate, invoice_tax_note, currency, status, role FROM resellers WHERE id = ?', [$match[1]]);
                    if ($accounts === []) { throw new ApiException(404, 'user_not_found', 'Account was not found.'); }
                    if ($method === 'POST') {
                        $action = $input['action'] ?? 'user.update';
                        if (!in_array($action, ['user.update', 'user.status', 'user.role', 'user.password', 'tokens.revoke'], true)) {
                            throw new ApiException(422, 'invalid_action', 'Choose an action offered on this account page.');
                        }
                        // The URL selects the account; submitted UUIDs cannot retarget an action.
                        Admin::perform($this->pdo, $this->user['id'], $action, array_replace($input, ['reseller_id' => $match[1]]), $ip);
                        $_SESSION['flash'] = 'Account saved. Username, password or status changes may revoke its API tokens and panel sessions.';
                        return $this->redirect($response, $path);
                    }
                    return $this->render($response, 'account_edit.twig', ['title' => $this->labels['manage_account'] . ': ' . $accounts[0]['username'], 'section' => 'resellers', 'account' => $accounts[0]]);
                }
                if ($method === 'GET' && preg_match('#^/admin/jobs/([a-f0-9-]{36})$#D', $path, $match)) {
                    $job = Ledger::fetchJob($this->pdo, $match[1]);
                    $owner = PanelData::rows($this->pdo, 'SELECT r.id, r.username FROM resellers r JOIN epp_jobs j ON j.reseller_id = r.id WHERE j.id = ?', [$match[1]])[0];
                    return $this->render($response, 'job.twig', ['title' => $this->labels['admin_job_details'], 'job' => $job, 'admin_job' => true, 'owner' => $owner,
                        'result' => json_encode($job['result'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
                $section = substr($path, 7);
                if (!isset(self::SECTIONS[$section])) {
                    throw new ApiException(404, 'not_found', 'Page was not found.');
                }
                if ($method === 'POST') {
                    $action = $input['action'] ?? null;
                    if (!in_array($action, self::SECTIONS[$section], true)) {
                        throw new ApiException(422, 'invalid_action', 'Choose an action offered on this page.');
                    }
                    if ($section === 'registries' && $action === 'registry.save' && ($input['registry_id'] ?? '') !== '') {
                        throw new ApiException(422, 'invalid_action', 'Open the registry edit page to update an existing registry.');
                    }
                    if ($section === 'registries' && $action === 'registry.save' && ($input['registry_fields'] ?? '') === '1') {
                        $input['config_json'] = Util::json(RegistryForm::config(DomainParams::text($input,'profile'),$input));
                    }
                    $id = Admin::perform($this->pdo, $this->user['id'], $action, $input, $ip);
                    $_SESSION['flash'] = 'Saved. Reference: ' . $id;
                    $page = $this->page($request);
                    return $this->redirect($response, $path . ($page > 1 ? '?page=' . $page : ''));
                }
                return $this->admin($response, $section, $this->page($request));
            }
            if ($path === '/wallet/deposits' && $method === 'POST') {
                $amount = Util::money($input['amount'] ?? null);
                $reference = $input['reference'] ?? null;
                if (!is_string($reference) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/D', $reference) !== 1) {
                    throw new ApiException(422, 'invalid_reference', 'Deposit reference must contain 8-128 safe ASCII characters.');
                }
                $deposit = $this->api->deposit($_SESSION['api_token'], $amount, $this->user['currency'], $reference);
                if (!is_string($deposit['deposit_uuid'] ?? null) || !Util::isUuid($deposit['deposit_uuid'])) {
                    throw new ApiException(502, 'invalid_deposit', 'The API did not return a deposit reference. Check deposit history before retrying with the same reference.');
                }
                $_SESSION['flash'] = 'Deposit request recorded. Reference: ' . $deposit['deposit_uuid'] . '. Funds are credited only after administrator approval.';
                return $this->redirect($response, '/wallet');
            }
            if ($method === 'POST' && preg_match('#^/jobs/([a-f0-9-]{36})/reconcile$#D', $path, $match)) {
                $this->api->schedule($_SESSION['api_token'], $match[1]);
                return $this->redirect($response, '/jobs/' . $match[1]);
            }
            if ($path === '/lifecycle' && $method === 'POST') {
                $command = $input['command'] ?? '';
                if (!in_array($command, ['domain.restore', 'domain.restore_report', 'domain.transfer'], true)
                    || !is_string($input['registry_id'] ?? null) || !Util::isUuid($input['registry_id'])
                    || !is_string($input['key'] ?? null) || !Util::isUuid($input['key'])) {
                    throw new ApiException(422, 'invalid_lifecycle_action', 'Invalid lifecycle action.');
                }
                $params = ['domainname' => Ownership::name($input['domainname'] ?? null, 'domain')];
                if ($command === 'domain.transfer') {
                    if (!in_array($input['op'] ?? '', ['query', 'cancel'], true)) {
                        throw new ApiException(422, 'invalid_lifecycle_action', 'Only transfer query or cancellation is offered here.');
                    }
                    $params['op'] = $input['op'];
                } elseif ($command === 'domain.restore_report') {
                    foreach (['pre_data', 'post_data', 'deleted_at', 'restored_at', 'reason', 'other'] as $field) { $params[$field] = $input[$field] ?? ''; }
                    $params['statements'] = [$input['statement1'] ?? '', $input['statement2'] ?? ''];
                    Rgp::validate($params);
                }
                if ($command === 'domain.restore') {
                    $premium = Premium::prepare($this->pdo, $input['registry_id'], $this->user['id'], $command, $params);
                    Premium::confirm($premium ? [$params['domainname'] => $premium] : [], $input);
                }
                $job = $this->api->lifecycle($_SESSION['api_token'], $input['registry_id'], $command, $params, $input['key']);
                return $this->redirect($response, '/jobs/' . $job['job_uuid']);
            }
            if ($path === '/checks' && $method === 'POST') {
                return $this->redirect($response, '/checks?batch=' . $this->submitChecks($input));
            }
            if ($method !== 'GET') {
                throw new ApiException(405, 'method_not_allowed', 'This page is read-only.');
            }
            if (preg_match('#^/jobs/([a-f0-9-]{36})$#D', $path, $matches)) {
                $job = $this->api->detail($_SESSION['api_token'], $matches[1]);
                return $this->render($response, 'job.twig', ['title' => $this->labels['job_details'], 'job' => $job, 'key' => Util::uuid(),
                    'result' => json_encode($job['result'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            if (preg_match('#^/checks/([a-f0-9-]{36})$#D', $path, $matches)) {
                $job = $this->api->job($_SESSION['api_token'], $matches[1]);
                return $this->render($response, 'check.twig', ['title' => 'Availability result', 'job' => $job,
                    'result' => json_encode($job['result'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            return $this->reseller($response, $path, $this->page($request), $request->getQueryParams());
        } catch (ApiException $e) {
            if ($e->errorCode === 'confirm_premium') {
                $id = Util::uuid();
                $input['_approved'] = $e->details;
                $_SESSION['premium'] = ['id' => $id, 'path' => $path, 'user' => $this->user['id'], 'expires' => time() + 600,
                    'request' => Crypto::encrypt(Util::json($input), 'premium:' . $id)];
                return $this->render($response, 'premium.twig', ['title' => 'Confirm premium pricing',
                    'prices' => $e->details, 'confirmation' => $id, 'auto' => ($input['action'] ?? '') === 'auto-renew']);
            }
            return $this->render($response->withStatus($e->httpStatus), $path === '/login' ? 'login.twig' : 'error.twig',
                ['title' => $path === '/login' ? 'Sign in' : 'Request could not be completed', 'error' => $e->getMessage(),
                    'passkeys_available' => $path === '/login' && PanelPasskeys::available(),
                    'show_totp' => in_array($e->errorCode, ['totp_required', 'invalid_totp'], true),
                    'login_username' => is_string($input['username'] ?? null) && strlen($input['username']) <= 64 ? $input['username'] : '',
                    'return_path' => $path === '/cart' || ($path === '/domains' && isset($input['cart_domain'])) ? '/cart' : null,
                    'billing_incomplete' => $e->errorCode === 'billing_incomplete']);
        } catch (PDOException $e) {
            error_log('panel.database_error sqlstate=' . $e->getCode());
            return $this->render($response->withStatus(409), 'error.twig', ['title' => 'Change could not be saved',
                'error' => 'The record conflicts with existing data, references an unavailable record, or the database is temporarily unavailable.']);
        } catch (\JsonException) {
            return $this->render($response->withStatus(422), 'error.twig', ['title' => 'Invalid JSON', 'error' => 'Enter a valid registry configuration object.']);
        } catch (\RuntimeException $e) {
            // Registry/config validation messages contain field names, never stored registry secrets.
            if (str_starts_with($path, '/admin/')) {
                return $this->render($response->withStatus(422), 'error.twig', ['title' => 'Invalid configuration', 'error' => $e->getMessage()]);
            }
            error_log('panel.request_failed type=' . get_class($e));
            return $this->render($response->withStatus(503), 'error.twig', ['title' => 'Service unavailable', 'error' => 'The request could not be completed.']);
        } catch (Throwable $e) {
            error_log('panel.request_failed type=' . get_class($e));
            return $this->render($response->withStatus(503), 'error.twig', ['title' => 'Service unavailable', 'error' => 'The request could not be completed.']);
        }
    }


    private function cart(ServerRequestInterface $request): array
    {
        return Config::get('PLATFORM_MODE') === 'registrar'
            ? Storefront::readCart($request->getCookieParams()[Storefront::cookieName()] ?? null) : [];
    }

    private function loginDestination(ServerRequestInterface $request): string
    {
        if ($this->cart($request) !== [] && Storefront::enabled($this->pdo)
            && (int) (PanelSession::user($this->pdo)['role'] ?? 0) === 1) {
            return '/cart';
        }
        return '/';
    }

    private function storefront(ServerRequestInterface $request, ResponseInterface $response, array $input, string $ip): ResponseInterface
    {
        $path = $this->requestPath;
        $post = $request->getMethod() === 'POST';
        $query = $request->getQueryParams();
        if (!Storefront::enabled($this->pdo)) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $catalog = Storefront::catalog($this->pdo);
        $cart = $this->cart($request);
        $data = ['cart_count' => count($cart), 'path' => $path];
        if ($path === '/pricing') {
            if ($post) {
                throw new ApiException(405, 'method_not_allowed', 'This page is read-only.');
            }
            return $this->render($response, 'storefront_pricing.twig', $data + ['title' => 'Domain pricing', 'catalog' => $catalog,
                'show_restore' => array_filter(array_column($catalog, 'restore')) !== []]);
        }
        if ($path === '/cart') {
            return $this->storefrontCart($response, $data, $input, $catalog, $cart, $post);
        }
        $search = $_SESSION['public_domain_search'] ?? ['query' => '', 'names' => []];
        if ($post) {
            try {
                $name = Storefront::domain($input['domain'] ?? null);
                $names = Storefront::candidates($catalog, $name);
                PublicDomainChecks::submit($this->pdo, $catalog, $names, $ip);
                $_SESSION['public_domain_search'] = ['query' => $name, 'names' => $names];
                return $this->redirect($response, '/search');
            } catch (ApiException $e) {
                return $this->render($response->withStatus($e->httpStatus), 'storefront_search.twig', $data + [
                    'title' => 'Domain search', 'error' => $e->getMessage(), 'results' => [],
                    'search' => is_string($input['domain'] ?? null) ? mb_substr($input['domain'], 0, 253) : '',
                ]);
            }
        }

        $results = [];
        foreach ($search['names'] as $name) {
            $listing = Storefront::listing($catalog, $name);
            $status = $listing === null ? 'unsupported' : ($listing['registration'] === [] ? 'unpriced'
                : PublicDomainChecks::status($this->pdo, $listing, $name));
            if ($listing !== null) { PublicDomainChecks::applyPrice($this->pdo, $listing, $name); }
            $results[$name] = ['status' => $status, 'listing' => $listing];
        }
        if (($query['status'] ?? null) === '1') {
            $response->getBody()->write(Util::json((object) array_map(fn ($row) => $row['status'], $results)));
            return $response->withHeader('Content-Type', 'application/json');
        }
        return $this->render($response, 'storefront_search.twig', $data + ['title' => 'Domain search',
            'search' => $search['query'], 'results' => $results, 'cart' => $cart]);
    }

    private function storefrontCart(ResponseInterface $response, array $data, array $input, array $catalog, array $cart, bool $post): ResponseInterface
    {
        if ($post) {
            $name = Ownership::name($input['domain'] ?? null, 'domain');
            if (($input['action'] ?? null) === 'remove') {
                unset($cart[$name]);
            } elseif (($input['action'] ?? null) === 'add') {
                $years = DomainParams::years($input);
                $listing = Storefront::listing($catalog, $name);
                if ($listing === null || !isset($listing['registration'][$years])
                    || !in_array($name, $_SESSION['public_domain_search']['names'] ?? [], true)
                    || PublicDomainChecks::status($this->pdo, $listing, $name) !== 'available') {
                    throw new ApiException(422, 'domain_unavailable', 'Search for the domain again to confirm the registration term and availability.');
                }
                if (!isset($cart[$name]) && count($cart) >= Storefront::CART_LIMIT) {
                    throw new ApiException(422, 'cart_full', 'Your cart can hold up to five domains. Remove one before adding another.');
                }
                $cart[$name] = $years;
            } else {
                throw new ApiException(422, 'invalid_cart_action', 'Choose a cart action.');
            }
            return $this->redirect($response->withAddedHeader('Set-Cookie', Storefront::cartCookie($cart)), '/cart');
        }

        $items = [];
        foreach ($cart as $name => $years) {
            $listing = Storefront::listing($catalog, $name);
            if ($listing !== null) { PublicDomainChecks::applyPrice($this->pdo, $listing, $name); }
            $price = $listing['registration'][$years] ?? null;
            $items[$name] = ['years' => $years, 'price' => $price,
                'can_checkout' => $price !== null && $this->user !== null && Domains::checkoutEnabled($this->user)
                    && Storefront::canCheckout($this->pdo, $this->user['id'], $name, $listing)];
        }
        return $this->render($response, 'storefront_cart.twig', $data + ['title' => 'Your cart', 'items' => $items]);
    }


    private function stripeWebhook(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $response->withStatus(405)->withHeader('Allow', 'POST');
        }
        $limit = Config::int('API_MAX_BODY_BYTES', 262144);
        if ($request->getBody()->getSize() > $limit) {
            return $response->withStatus(413);
        }
        $payload = (string) $request->getBody();
        if (strlen($payload) > $limit) {
            return $response->withStatus(413);
        }
        try {
            Payments::stripe($this->pdo)->webhook($payload, $request->getHeaderLine('Stripe-Signature'));
            return $response->withStatus(204);
        } catch (ApiException $e) {
            return $response->withStatus($e->httpStatus);
        } catch (Throwable $e) {
            error_log('stripe.settlement_failed type=' . get_class($e));
            return $response->withStatus(503);
        }
    }

    private function openCheckout(ResponseInterface $response, Payments $service, array $payment, string $path): ResponseInterface
    {
        try {
            $destination = $service->checkout($payment) ?? $path;
        } catch (ApiException $e) {
            $_SESSION['flash'] = $e->getMessage();
            $destination = $path;
        }
        return $this->redirect($response->withHeader('Cache-Control', 'no-store'), $destination);
    }

    private function paymentPage(ServerRequestInterface $request, ResponseInterface $response, string $id, array $input): ResponseInterface
    {
        $path = '/payments/' . $id;
        $payment = Payments::find($this->pdo, $id, $this->user['id']);
        if ($request->getMethod() === 'POST') {
            $service = Payments::stripe($this->pdo);
            if (($input['action'] ?? null) === 'refund') {
                try {
                    $service->refund($this->user['id'], $id);
                } catch (ApiException $e) {
                    $_SESSION['flash'] = $e->getMessage();
                }
                return $this->redirect($response, $payment['order_id'] === null ? $path : '/orders/' . $payment['order_id']);
            }
            if (($input['action'] ?? null) !== 'checkout') {
                throw new ApiException(422, 'invalid_action', 'Choose an available payment action.');
            }
            return $this->openCheckout($response, $service, $payment, $path);
        }
        return $this->render($response->withHeader('Cache-Control', 'no-store'), 'payment.twig', [
            'title' => $this->labels['wallet_payment'], 'payment' => $payment, 'stripe_enabled' => StripeGateway::enabled(),
        ]);
    }

    private function orderPage(ServerRequestInterface $request, ResponseInterface $response, string $id, array $input): ResponseInterface
    {
        $owner = $this->user['id'];
        $path = '/orders/' . $id;
        $order = Domains::order($this->pdo, $owner, $id);
        if ($request->getMethod() === 'POST') {
            if (!Domains::checkoutEnabled($this->user)) {
                throw new ApiException(403, 'order_unavailable', 'Domain checkout is available for registrar customers.');
            }
            if (($input['action'] ?? null) === 'accept_claims') {
                Domains::acceptClaims($this->pdo, $owner, $id, $input['accepted'] ?? null);
                return $this->redirect($response, $path);
            }
            if (($input['action'] ?? null) === 'wallet') {
                try {
                    Domains::payOrderFromWallet($this->pdo, $owner, $id);
                } catch (ApiException $e) {
                    $_SESSION['flash'] = $e->getMessage();
                }
                return $this->redirect($response, $path);
            }
            if (($input['action'] ?? null) !== 'stripe') {
                throw new ApiException(422, 'invalid_action', 'Choose a payment method.');
            }
            $service = Payments::stripe($this->pdo);
            try {
                $payment = $service->startOrder($owner, $id);
            } catch (ApiException $e) {
                $_SESSION['flash'] = $e->getMessage();
                return $this->redirect($response, $path);
            }
            return $this->openCheckout($response, $service, $payment, $path);
        }
        $payment = PanelData::rows($this->pdo, 'SELECT id, status, amount, currency, provider_refund
            FROM wallet_payments WHERE order_id = ? AND reseller_id = ? ORDER BY created_at DESC, id DESC LIMIT 1', [$id, $owner])[0] ?? null;
        $price = $order['order_price'];
        $lastStep = $order['data']['steps'][array_key_last($order['data']['steps'])];
        foreach ($order['data']['steps'] as $step) {
            if (in_array($step['status'], ['rejected', 'unknown'], true)) {
                $lastStep = $step;
                break;
            }
        }
        $billing = $order['data']['purchase_billing'] ?? null;
        $tax = null;
        if ($billing !== null) {
            $rate = $billing['buyer']['invoice_vat_rate'];
            $tax = Invoices::splitVat($price, $rate) + ['rate' => $rate, 'country' => $billing['buyer']['country_code']];
        }
        $document = $order['status'] === 'succeeded' && $lastStep['job_uuid'] !== null
            ? PanelData::rows($this->pdo, 'SELECT id, document_type FROM invoices WHERE purchase_job_id = ? AND reseller_id = ?',
                [$lastStep['job_uuid'], $owner])[0] ?? null
            : null;
        $action = $order['data']['action'];
        $domainUrl = '/domains/' . $order['registry_id'] . '/' . $order['domainname'];
        $retryUrl = match ($action) {
            'renew' => $domainUrl . '#renew',
            'transfer-request' => '/transfers',
            default => '/domains?register=' . rawurlencode($order['domainname']) . '#create-domain',
        };
        $notice = null;
        $availability = $order['status'] === 'review' ? Domains::orderAvailability($this->pdo, $order, $notice) : null;
        return $this->render($response->withHeader('Cache-Control', 'no-store'), 'order.twig', [
            'title' => Domains::orderLabel($action) . ' · ' . $order['domainname'],
            'id' => $id, 'action' => $action, 'domain_url' => $domainUrl, 'retry_url' => $retryUrl, 'status' => $order['status'],
            'premium' => $order['data']['premium'] ?? null,
            'years' => $order['data']['years'], 'price' => $price, 'currency' => $order['order_currency'],
            'availability' => $availability, 'tmch_notice' => $notice, 'domain_name' => $order['domainname'],
            'enough_wallet' => Util::compareMoney($this->user['available_balance'], $price) >= 0,
            'stripe_enabled' => StripeGateway::enabled(), 'payment' => $payment,
            'checkout_enabled' => Domains::checkoutEnabled($this->user),
            'dns_warning' => $order['data']['dns_warning'] ?? null,
            'job_id' => $lastStep['job_uuid'], 'message' => $lastStep['message'] ?? '', 'tax' => $tax, 'document' => $document,
        ]);
    }

    private function tmchPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $id = $request->getQueryParams()['check'] ?? null;
        $name = '';
        $notice = null;
        if ($id !== null) {
            if ($this->user === null || !is_string($id) || !Util::isUuid($id)) {
                throw new ApiException(404, 'notice_not_found', 'The claims notice was not found.');
            }
            $check = Ledger::fetchJob($this->pdo, $id, $this->user['id']);
            $entry = $check['result']['domains'][0] ?? [];
            $name = $entry['name'] ?? '';
            $notice = $check['command'] === 'domain.check' && $check['status'] === 'succeeded' ? ($entry['tmch_notice'] ?? null) : null;
            if ($notice === null || strtotime($notice['notAfter']) <= time()) {
                throw new ApiException(404, 'notice_not_found', 'Run a single-domain check to retrieve a current claims notice.');
            }
        }
        return $this->render($response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex'), 'tmch.twig', [
            'title' => 'Trademark Claims', 'tmch_notice' => $notice, 'domain_name' => $name, 'check_id' => $id,
        ]);
    }

    private function passkeyAction(ServerRequestInterface $request, ResponseInterface $response, string $method, string $route, string $step, array $input, string $ip): ResponseInterface
    {
        try {
            if ($method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'Use POST for passkey requests.');
            }
            $flow = match ($route) {
                'login/passkey' => 'login',
                'account/security/passkey' => 'enroll',
                'account/security/confirm' => 'confirm',
            };
            if (($flow === 'login') !== ($this->user === null)) {
                throw new ApiException(403, 'passkey_request_unavailable', 'Open the appropriate sign-in or security page to continue.');
            }
            if ($step === 'options') {
                $result = $this->passkeys->options($flow, $this->user, $ip);
            } else {
                $this->passkeys->verify($flow, $this->user, $input, $ip);
                $result = ['location' => $flow === 'login' ? $this->loginDestination($request) : '/account/security'];
            }
        } catch (ApiException $e) {
            $result = ['error' => $e->getMessage()];
            $response = $response->withStatus($e->httpStatus);
        }
        $response->getBody()->write(Util::json($result));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function securityPage(ResponseInterface $response, string $method, array $input, string $ip): ResponseInterface
    {
        $data = ['title' => 'Account security', 'passkeys_available' => PanelPasskeys::available()];
        if ($method === 'POST') {
            try {
                switch ($input['action'] ?? null) {
                    case 'confirm':
                        $password = $input['password'] ?? null;
                        if (!is_string($password)) {
                            throw new ApiException(422, 'invalid_password', 'Enter your current password.');
                        }
                        Auth::login($this->pdo, $this->user['username'], $password, $ip, $input['totp'] ?? null, $this->user['id']);
                        $_SESSION['identity_confirmed_at'] = time();
                        break;
                    case 'totp-start':
                        $this->security->startTotp($this->user['id']);
                        break;
                    case 'totp-enable':
                        $codes = $this->security->enableTotp($this->user, $input['totp'] ?? null, $ip);
                        return $this->recoveryCodesPage($response, $codes);
                    case 'totp-recovery-replace':
                        $codes = $this->security->replaceRecoveryCodes($this->user, $ip);
                        return $this->recoveryCodesPage($response, $codes);
                    case 'totp-disable':
                        $this->security->disableTotp($this->user, $ip);
                        $_SESSION['flash'] = 'Your authenticator app was removed.';
                        break;
                    case 'passkey-remove':
                        $this->security->removePasskey($this->user, $input['passkey_id'] ?? null, $ip);
                        $_SESSION['flash'] = 'Your passkey was removed.';
                        break;
                    case 'api-credential-create':
                        $data['issued_token'] = $this->security->createApiCredential($this->user, $input, $ip);
                        return $this->render($response, 'security.twig', $data + $this->security->settings($this->user));
                    case 'api-credential-revoke':
                        $this->security->revokeApiCredential($this->user, $input['credential_id'] ?? null, $ip);
                        $_SESSION['flash'] = 'API credential revoked.';
                        break;
                    default:
                        throw new ApiException(422, 'invalid_security_action', 'Choose an account security action.');
                }
                return $this->redirect($response, '/account/security');
            } catch (ApiException $e) {
                $response = $response->withStatus($e->httpStatus);
                $data['error'] = $e->getMessage();
            }
        }
        return $this->render($response, 'security.twig', $data + $this->security->settings($this->user));
    }

    private function recoveryCodesPage(ResponseInterface $response, #[\SensitiveParameter] array $codes): ResponseInterface
    {
        $text = "Namingo recovery codes\nAccount " . $this->user['username'] . "\nPanel " . rtrim(Config::required('PANEL_ORIGIN'), '/')
            . "\n\nUse one code with your password if you cannot access your authenticator app.\nEach code works once.\n\n"
            . implode("\n", $codes) . "\n";
        return $this->render($response, 'recovery_codes.twig', [
            'title' => 'Save your recovery codes',
            'recovery_codes' => $codes,
            'recovery_download' => base64_encode($text),
        ]);
    }

    private function registrationLookup(ServerRequestInterface $request, ResponseInterface $response, array $input, string $ip): ResponseInterface
    {
        $protocols = RegistrationLookup::protocols();
        if ($protocols === []) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $data = ['title' => 'Domain lookup', 'protocols' => $protocols, 'wide_content' => true];
        if ($request->getMethod() === 'POST') {
            $data['domain'] = is_string($input['domain'] ?? null) && strlen($input['domain']) <= 1024 ? $input['domain'] : '';
            try {
                $data = array_replace($data, RegistrationLookup::lookup($this->pdo, $input['type'] ?? null, $input['domain'] ?? null, $ip));
            } catch (ApiException $e) {
                $data['error'] = $e->getMessage();
                $response = $response->withStatus($e->httpStatus);
            }
        }
        return $this->render($response, 'whois.twig', $data);
    }

    private function registrantContact(ServerRequestInterface $request, ResponseInterface $response, array $input, string $ip): ResponseInterface
    {
        if (!RegistrantContact::available()) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $post = $request->getMethod() === 'POST';
        $domain = $post ? ($input['domain'] ?? null) : ($request->getQueryParams()['domain'] ?? null);
        $data = ['title' => 'Contact domain registrant', 'domain' => ''];
        if ($post) {
            foreach (['name' => 100, 'email' => 254, 'message' => 4000] as $field => $limit) {
                $value = $input[$field] ?? '';
                if (is_string($value) && strlen($value) <= 4 * $limit && mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0")) {
                    $data[$field] = $value;
                }
            }
        }
        try {
            if ($domain !== null && $domain !== '') {
                $data['domain'] = RegistrantContact::domain($domain);
            }
            if ($post) {
                $domain = RegistrantContact::send($this->pdo, $input, $ip);
                $_SESSION['flash'] = 'Your message has been forwarded to the domain registrant.';
                return $this->redirect($response, '/contact?domain=' . rawurlencode($domain));
            }
        } catch (ApiException $e) {
            $data['error'] = $e->getMessage();
            $response = $response->withStatus($e->httpStatus);
        }
        return $this->render($response, 'registrant_contact.twig', $data);
    }

    private function registrationValidation(ServerRequestInterface $request, ResponseInterface $response, array $input, string $ip): ResponseInterface
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar') {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $post = $request->getMethod() === 'POST';
        $token = $post ? ($input['token'] ?? null) : ($request->getQueryParams()['token'] ?? null);
        if ($post) {
            Auth::limitLogin($this->pdo, 'registration-validation:' . $ip);
        }
        if (($post || $token !== null) && (!ValidationEpp::validToken($token)
            || ($post && !ValidationEpp::confirmToken($this->pdo, $token)))) {
            throw new ApiException(400, 'invalid_validation_link', 'This verification link is invalid or no longer current. Use your latest validation email or contact support.');
        }
        return $this->render($response, 'validation.twig', [
            'title' => 'Registration contact verification', 'confirmed' => $post, 'token' => $post ? null : $token,
        ]);
    }

    private function accountAccess(ServerRequestInterface $request, ResponseInterface $response, string $page, array $input, string $ip): ResponseInterface
    {
        if (!PanelAccounts::emailAvailable()) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $title = match ($page) {
            'register', 'verify-email' => 'Create a ' . strtolower($this->labels['account_role']) . ' account',
            'forgot-password' => 'Forgot password',
            'reset-password' => 'Reset password',
            'recovery-email' => 'Recovery email',
            'confirm-recovery-email' => 'Confirm recovery email',
        };
        $post = $request->getMethod() === 'POST';
        $asksForToken = in_array($page, ['verify-email', 'reset-password', 'confirm-recovery-email'], true);
        $token = $post ? ($input['token'] ?? null) : ($request->getQueryParams()['token'] ?? null);
        $data = ['title' => $title, 'page' => $page, 'path' => $this->requestPath];
        if ($asksForToken) {
            $data['verified_address'] = $this->accounts->inspectLink($page, $token);
            $data['token'] = $token;
        }
        if ($page === 'recovery-email') {
            $data['current_email'] = $this->accounts->recoveryEmail($this->user['id']);
        }
        $hashes = [];
        if ($page === 'verify-email') {
            $loader = $this->view->getEnvironment()->getLoader();
            foreach (['terms', 'privacy'] as $policy) {
                $hashes[] = hash('sha256', $loader->getSourceContext($this->policyTemplate($policy))->getCode(), true);
            }
            $data['policy_revision'] = bin2hex(implode('', $hashes));
        }
        if (!$post) {
            return $this->render($response, 'account_access.twig', $data);
        }
        try {
            if ($asksForToken) {
                $id = $this->accounts->complete($page, $token, $input, $ip, $hashes);
                if ($page === 'reset-password' && $this->user !== null && $this->user['id'] === $id) {
                    PanelSession::clear();
                }
            } else {
                match ($page) {
                    'register' => $this->accounts->requestRegistration($input, $ip),
                    'forgot-password' => $this->accounts->requestReset($input, $ip),
                    'recovery-email' => $this->accounts->requestRecoveryEmail($this->user['id'], $input, $ip),
                };
            }
        } catch (ApiException $e) {
            if ($e->errorCode === 'invalid_account_link') {
                throw $e;
            }
            return $this->render($response->withStatus($e->httpStatus), 'account_access.twig', $data + [
                'error' => $e->getMessage(),
                'email' => is_string($input['email'] ?? null) ? $input['email'] : '',
                'username' => is_string($input['username'] ?? null) ? $input['username'] : '',
            ]);
        }
        $_SESSION['flash'] = match ($page) {
            'register', 'recovery-email' => 'Check your email for a confirmation link.',
            'forgot-password' => 'If the details match an account with a verified recovery email, we’ve sent a reset link.',
            'verify-email' => 'Your account is ready. Sign in to continue.',
            'reset-password' => 'Your password has been changed. Use your existing sign-in method to continue.',
            'confirm-recovery-email' => 'Your recovery email is verified.',
        };
        return $this->redirect($response, match ($page) {
            'register', 'forgot-password', 'recovery-email' => $this->requestPath,
            'confirm-recovery-email' => $this->user === null ? '/login' : '/account/recovery-email',
            'reset-password', 'verify-email' => '/login',
        });
    }

    private function policyTemplate(string $policy): string
    {
        $custom = $policy . '.custom.twig';
        return $this->view->getEnvironment()->getLoader()->exists($custom) ? $custom : $policy . '.twig';
    }

    private function dns(ServerRequestInterface $request, ResponseInterface $response, ?string $registry,
        ?string $name, array $input, string $ip): ResponseInterface
    {
        $owner = $this->user['id'];
        if ($request->getMethod() === 'POST') {
            if ($registry === null) {
                if (($input['action'] ?? null) !== 'create') {
                    throw new ApiException(422, 'invalid_dns_action', 'Choose a valid DNS action.');
                }
                $domain = DnsZones::findDomain($this->pdo, $owner, $input['domain'] ?? null);
                $registry = $domain['registry_id'];
                $name = $domain['object_name'];
            }
            DnsZones::change($this->pdo, $owner, $registry, $name, $input);
            Audit::record($this->pdo, $owner, 'dns.zone_change', 'domain', null, $ip, ['action' => $input['action'], 'domain' => $name, 'registry_id' => $registry]);
            $_SESSION['flash'] = 'DNS changes saved.';
            return $this->redirect($response, '/dns/' . $registry . '/' . $name);
        }

        $page = $this->page($request);
        $data = ['title' => 'DNS hosting', 'page' => $page, 'paginate' => true,
            'dns_enabled' => DnsZones::enabled(), 'nameservers' => DnsZones::nameservers(), 'record_types' => DnsZones::TYPES];
        if ($registry === null) {
            return $this->render($response, 'dns.twig', $data + ['path' => '/dns'] + DnsZones::listing($this->pdo, $owner, $page));
        }
        return $this->render($response, 'dns.twig', array_replace($data, ['title' => 'DNS · ' . $name,
            'path' => '/dns/' . $registry . '/' . $name, 'domain_name' => $name,
            'domain_path' => '/domains/' . $registry . '/' . $name]) + DnsZones::detail($this->pdo, $owner, $registry, $name, $page));
    }

    private function support(ServerRequestInterface $request, ResponseInterface $response, bool $admin,
        ?string $id, array $input, string $ip): ResponseInterface
    {
        $base = $admin ? '/admin/support' : '/support';
        $actor = $admin ? $this->user : array_replace($this->user, ['role' => 1]);
        if ($request->getMethod() === 'POST') {
            if ($id === null && !$admin && ($input['action'] ?? null) === 'create') {
                $id = Support::create($this->pdo, $actor, $input);
                $action = 'create';
            } elseif ($id !== null) {
                Support::change($this->pdo, $actor, $id, $input);
                $action = $input['action'];
            } else {
                throw new ApiException(422, 'invalid_ticket_action', 'Choose a valid ticket action.');
            }
            Audit::record($this->pdo, $actor['id'], 'support.' . $action, 'ticket', $id, $ip,
                $action === 'assign' ? ['assignee' => $input['assignee']] : []);
            return $this->redirect($response, $base . '/' . $id);
        }

        $page = $this->page($request);
        $data = ['title' => 'Support tickets', 'section' => $admin ? 'support' : null, 'support_base' => $base,
            'page' => $page, 'paginate' => true, 'path' => $id === null ? $base : $base . '/' . $id,
            'priorities' => Support::PRIORITIES, 'categories' => Support::CATEGORIES];
        if ($id === null) {
            return $this->render($response, 'support.twig', $data + Support::listing($this->pdo, $actor, $page));
        }
        $detail = Support::detail($this->pdo, $actor, $id, $page);
        if ($admin) {
            $data['staff'] = PanelData::rows($this->pdo, "SELECT id, username FROM resellers WHERE role = 0 AND status = 'active' ORDER BY username, id");
        }
        return $this->render($response, 'support.twig', $data + $detail);
    }

    private function invoices(ServerRequestInterface $request, ResponseInterface $response, bool $admin, ?string $id, bool $pdf, array $input, string $ip): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control','private, no-store');
        $path = $admin ? '/admin/invoices' : '/invoices';
        $actor = $admin ? $this->user : array_replace($this->user, ['role'=>1]);
        $data = ['title'=>$admin ? 'Manage invoices' : 'Your invoices', 'section'=>$admin ? 'invoices' : null, 'path'=>$path];
        if ($id === null) {
            if ($request->getMethod() !== 'GET') { throw new ApiException(405, 'method_not_allowed', 'Use GET to list invoices.'); }
            $page = $this->page($request);
            return $this->render($response, 'invoices.twig', $data + Invoices::listing($this->pdo,$actor,$page) + ['page'=>$page,'paginate'=>true]);
        }
        $invoice = Invoices::get($this->pdo,$actor,$id);
        if ($request->getMethod() === 'POST') {
            if (!$admin || $pdf) { throw new ApiException(403, 'admin_required', 'Only administrators can send invoice emails.'); }
            if (($input['action'] ?? '') !== 'retry-email' || ($input['confirmed'] ?? '') !== '1') { throw new ApiException(422, 'confirmation_required', 'Confirm delivery was checked before emailing again.'); }
            $sent = InvoiceMailer::deliver($this->pdo,$id,new InvoiceStorage(),true);
            Audit::record($this->pdo,$actor['id'],'invoice.email_requested','invoice',$id,$ip,[]);
            $_SESSION['flash'] = $sent ? 'Invoice email sent.' : 'Invoice was already sent or is currently being processed.';
            return $this->redirect($response,$path.'/'.$id);
        }
        if ($pdf) {
            if ($invoice['status'] !== 'issued') { throw new ApiException(409, 'invoice_preparing', 'The invoice PDF is still being generated.'); }
            $bytes = (new InvoiceStorage())->read($invoice);
            $response->getBody()->write($bytes);
            return $response->withHeader('Content-Type','application/pdf')->withHeader('Cache-Control','private, no-store')
                ->withHeader('Pragma','no-cache')->withHeader('X-Content-Type-Options','nosniff')
                ->withHeader('Content-Security-Policy',"default-src 'none'; frame-ancestors 'self'")
                ->withHeader('Content-Disposition',(($request->getQueryParams()['download'] ?? '') === '1' ? 'attachment' : 'inline').'; filename="'.$invoice['invoice_number'].'.pdf"');
        }
        $data['title'] = $invoice['document_type'] === 'receipt' ? 'Receipt' : 'Invoice';
        return $this->render($response->withHeader('Cache-Control','private, no-store'), 'invoice.twig', $data + ['record'=>$invoice,'invoice'=>Invoices::decode($invoice)]);
    }

    private function transfers(ServerRequestInterface $request, ResponseInterface $response, bool $admin, array $input, string $ip): ResponseInterface
    {
        $path = $admin ? '/admin/transfers' : '/transfers';
        $actor = $admin ? $this->user : array_replace($this->user, ['role' => 1]);
        $retail = !$admin && Domains::checkoutEnabled($this->user);
        if ($request->getMethod() === 'POST') {
            Domains::refresh($this->pdo, $actor);
            $op = DomainParams::text($input, 'action');
            if ($retail && $op === 'checkout') {
                $id = Domains::prepareOrder($this->pdo, $actor, array_replace($input, ['action' => 'transfer-request']));
                return $this->redirect($response, '/orders/' . $id);
            }
            if ($op === 'request') {
                $batch = Domains::submit($this->pdo, $actor, array_replace($input, ['action' => 'transfer-request']), $ip);
            } else {
                if (!in_array($op, ['query', 'cancel', 'approve', 'reject'], true)) { throw new ApiException(422, 'invalid_action', 'Choose an available transfer action.'); }
                $transfer = Transfers::get($this->pdo, $actor, DomainParams::text($input, 'transfer_id'));
                if (!in_array($op, Transfers::actions($transfer), true)) { throw new ApiException(409, 'transfer_action_unavailable', 'This action is no longer available. Refresh the transfers list.'); }
                $domain = Domains::owned($this->pdo, $actor, $transfer['registry_id'], $transfer['domainname']);
                if ($domain['reseller_id'] !== $transfer['reseller_id']) { throw new ApiException(403, 'object_not_owned', 'Transfer belongs to a different account.'); }
                $batch = Domains::submit($this->pdo, $actor, array_replace($input, ['action' => 'transfer-' . $op]), $ip, $domain);
            }
            return $this->redirect($response, $path . '?batch=' . $batch);
        }
        $batch = $request->getQueryParams()['batch'] ?? null;
        if ($batch !== null && (!is_string($batch) || !Util::isUuid($batch))) { throw new ApiException(422, 'invalid_batch', 'Invalid operation reference.'); }
        $active = Domains::refresh($this->pdo, $actor, $batch);
        $ops = $batch === null ? [] : Domains::publicOperations(Domains::operations($this->pdo, $actor, $batch));
        $page = $this->page($request);
        $listing = Transfers::listing($this->pdo, $actor, $page);
        $version = hash('sha256', Util::json([$listing, $ops]));
        $pending = $active !== [] || array_filter($listing['rows'], fn ($r) => in_array($r['job_status'], ['queued', 'processing', 'pending'], true)) !== [];
        if (($request->getQueryParams()['format'] ?? '') === 'json') {
            $response->getBody()->write(Util::json(['version' => $version, 'pending' => $pending]));
            return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
        }
        return $this->render($response, 'transfers.twig', $listing + ['title' => $admin ? 'Manage transfers' : 'Your transfers',
            'section' => $admin ? 'transfers' : null, 'path' => $path, 'key' => Util::uuid(), 'operations' => $ops,
            'registry_fields' => DomainParams::TRANSFER_FIELDS,
            'retail_checkout' => $retail, 'order_key' => $retail ? Util::uuid() : null,
            'pending' => $pending, 'version' => $version, 'batch' => $batch, 'page' => $page, 'paginate' => true,
            'resellers' => $admin ? PanelData::rows($this->pdo, 'SELECT id, username FROM resellers ORDER BY username') : []]);
    }

    private function domains(ServerRequestInterface $request, ResponseInterface $response, bool $admin, ?string $registry, ?string $name, array $input, string $ip): ResponseInterface
    {
        $path = $admin ? '/admin/domains' : '/domains';
        $actor = $admin ? $this->user : array_replace($this->user, ['role' => 1]);
        $domain = $registry === null ? null : Domains::owned($this->pdo, $actor, $registry, $name);
        $url = $domain === null ? $path : $path . '/' . $domain['registry_id'] . '/' . $domain['object_name'];
        $retail = !$admin && Domains::checkoutEnabled($this->user);
        $cart = [];
        $cartName = '';
        $cartListing = null;
        if ($retail && $domain === null) {
            $cart = $this->cart($request);
            $cartName = $request->getMethod() === 'POST' ? ($input['cart_domain'] ?? '') : ($request->getQueryParams()['cart'] ?? '');
            if (!is_string($cartName) || !isset($cart[$cartName])) {
                $cartName = '';
            }
            if ($cartName !== '') {
                $cartListing = Storefront::listing(Storefront::catalog($this->pdo), $cartName);
                if ($cartListing === null || !isset($cartListing['registration'][$cart[$cartName]])
                    || !Storefront::canCheckout($this->pdo, $this->user['id'], $cartName, $cartListing)) {
                    $_SESSION['flash'] = 'This domain or registration term is no longer available for your account.';
                    return $this->redirect($response, '/cart');
                }
            }
        }
        if ($request->getMethod() === 'POST') {
            if ($retail && $domain === null) {
                if (($input['action'] ?? null) !== 'create') {
                    throw new ApiException(422, 'invalid_action', 'Choose a domain registration.');
                }
                if ($cartListing !== null) {
                    $input['domains'] = $cartName;
                    $input['years'] = $cart[$cartName];
                }
                $order = Domains::prepareOrder($this->pdo, $actor, $input, expectedRegistry: $cartListing['registry_id'] ?? null);
                if ($cartListing !== null) {
                    unset($cart[$cartName]);
                    $response = $response->withAddedHeader('Set-Cookie', Storefront::cartCookie($cart));
                }
                return $this->redirect($response, '/orders/' . $order);
            }
            if ($domain !== null && ($input['action'] ?? null) === 'auto-renew') {
                if ($admin) { throw new ApiException(403, 'auto_renewal_unavailable', 'Use your own domain page.'); }
                DomainRenewals::setDomainPreference($this->pdo, $this->user, $domain, $input['auto_renew'] ?? null, $ip, $input);
                $_SESSION['flash'] = 'Automatic renewal preference saved.';
                return $this->redirect($response, $url . '#renew');
            }
            if ($retail && $domain !== null && ($input['action'] ?? null) === 'renew') {
                return $this->redirect($response, '/orders/' . Domains::prepareOrder($this->pdo, $actor, $input, $domain));
            }
            $batch = Domains::submit($this->pdo, $actor, $input, $ip, $domain);
            return $this->redirect($response, $url . '?batch=' . $batch);
        }
        $batch = $request->getQueryParams()['batch'] ?? null;
        if ($batch !== null && (!is_string($batch) || !Util::isUuid($batch))) { throw new ApiException(422, 'invalid_batch', 'Invalid operation reference.'); }
        $active = Domains::refresh($this->pdo, $actor, $batch);
        $ops = Domains::operations($this->pdo, $actor, $batch, $domain);
        if ($domain !== null && $batch === null && $domain['active'] && $domain['job_id'] === null
            && Domains::needsInitialSync($ops)) {
            Domains::submit($this->pdo, $actor, ['key' => Util::uuid(), 'action' => 'sync'], $ip, $domain);
            $ops = Domains::operations($this->pdo, $actor, null, $domain);
        }
        $public = Domains::publicOperations($ops);
        $version = hash('sha256', Util::json($public));
        $pending = array_filter(array_merge($ops, $active), fn ($o) => in_array($o['status'], ['prepared', 'queued', 'processing', 'pending'], true)) !== [];
        if (($request->getQueryParams()['format'] ?? '') === 'json') {
            $response->getBody()->write(Util::json(['version' => $version, 'pending' => $pending]));
            return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
        }
        $data = ['title' => $admin ? 'Manage domains' : 'Your domains', 'section' => $admin ? 'domains' : null,
            'path' => $path, 'url' => $url, 'key' => Util::uuid(), 'operations' => $public, 'pending' => $pending,
            'version' => $version, 'batch' => $batch, 'page' => $this->page($request),
            'resellers' => $admin ? PanelData::rows($this->pdo, 'SELECT id, username FROM resellers ORDER BY username') : [],
            'retail_checkout' => $retail, 'purchase_invoicing' => $retail && Invoices::enabled(),
            'premium_enabled' => $domain !== null && Premium::settings($this->pdo, $domain['registry_id'], $domain['object_name']) !== null,
            'auto_dns' => DnsZones::enabled(),
            'registrar_nameservers' => $domain === null ? DomainParams::registrarNameservers() : [],
            'registry_fields' => DomainParams::REGISTRATION_FIELDS,
            'registration_form_open' => $cartListing !== null || ($retail && array_key_exists('register', $request->getQueryParams())),
            'registration_name' => $cartListing !== null ? $cartName
                : ($retail && is_string($request->getQueryParams()['register'] ?? null) ? $request->getQueryParams()['register'] : ''),
            'cart_domain' => $cartListing !== null ? $cartName : null,
            'cart_years' => $cart[$cartName] ?? null,
            'storefront_enabled' => $retail && $domain === null && Storefront::enabled($this->pdo),
            'tmch_enabled' => !$retail && $domain === null && (bool) $this->pdo->query('SELECT 1 FROM registry_tlds WHERE enabled = 1 AND use_tmch = 1 LIMIT 1')->fetchColumn(),
        ];
        if ($domain !== null) {
            $allOps = $batch === null ? $ops : Domains::operations($this->pdo, $actor, null, $domain);
            $info = Domains::info($allOps); $contacts = [];
            foreach ($info['contact'] ?? [] as $contact) {
                if (is_array($contact) && isset($contact['type'], $contact['id'])) { $contacts[$contact['type']] = $contact['id']; }
            }
            $expiry = Domains::expiry($domain, $info);
            $data += ['expiry' => $expiry, 'renewal_limit' => Domains::renewalLimit($expiry, null, $domain['profile']), 'domain' => $domain, 'info' => $info, 'contact_ids' => $contacts, 'hosts' => array_values($info['ns'] ?? []),
                'title' => 'Manage ' . $domain['object_name']];
            $data['title'] = 'Manage ' . $domain['object_name'];
            if ($domain['reseller_id'] === $this->user['id'] && DnsZones::usesRegistrarDns($domain, $info)) {
                $data['dns_path'] = '/dns/' . $domain['registry_id'] . '/' . $domain['object_name'];
            }
            $data['validation_available'] = ValidationEpp::status($this->pdo, $domain) !== null;
            return $this->render($response, 'domain.twig', $data);
        }
        return $this->render($response, 'domains.twig', $data + Domains::listing($this->pdo, $actor, $data['page']) + ['paginate' => true]);
    }

    private function contacts(ServerRequestInterface $request, ResponseInterface $response, bool $admin, ?string $id, array $input, string $ip): ResponseInterface
    {
        $path = $admin ? '/admin/contacts' : '/contacts';
        // The reseller workspace remains own-account-only, including when an administrator uses it.
        $actor = $admin ? $this->user : array_replace($this->user, ['role' => 1]);
        if ($request->getMethod() === 'POST') {
            $id ??= is_string($input['contact_id'] ?? null) ? $input['contact_id'] : '';
            Contacts::submit($this->pdo, $actor, $id, $input, $ip);
            $_SESSION['flash'] = 'Contact operation submitted. Registry outcomes and EPP errors are shown below.';
            if (!PanelData::rows($this->pdo, 'SELECT id FROM panel_contacts WHERE id = ?', [$id])) { return $this->redirect($response, $path); }
            return $this->redirect($response, $path . '/' . $id);
        }
        $page = $this->page($request);
        $registries = $admin ? PanelData::rows($this->pdo, 'SELECT id, name, profile FROM registries ORDER BY name')
            : PanelData::rows($this->pdo, 'SELECT r.id, r.name, r.profile FROM registries r JOIN reseller_registries a ON a.registry_id = r.id WHERE a.reseller_id = ? AND a.enabled = 1 AND r.enabled = 1 ORDER BY r.name', [$actor['id']]);
        $data = ['title' => $admin ? 'Manage contacts' : 'Your contacts', 'section' => $admin ? 'contacts' : null, 'path' => $path,
            'registry_options' => $registries, 'contact_fields' => Contacts::formFields(), 'key' => Util::uuid(),
            'resellers' => $admin ? PanelData::rows($this->pdo, 'SELECT id, username FROM resellers ORDER BY username') : []];
        if ($id !== null) {
            $contact = Contacts::get($this->pdo, $id, $actor);
            if ($contact === null) {
                if (($request->getQueryParams()['format'] ?? '') === 'json') {
                    $response->getBody()->write(Util::json(['deleted' => true]));
                    return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
                }
                return $this->redirect($response, $path);
            }
            $pending = array_filter($contact['registries'], fn ($link) => in_array($link['status'] ?? '', ['queued', 'processing'], true)) !== [];
            if (($request->getQueryParams()['format'] ?? '') === 'json') {
                $response->getBody()->write(Util::json(['version' => $contact['version'], 'pending' => $pending, 'deleted' => false]));
                return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
            }
            return $this->render($response, 'contact.twig', $data + ['title' => 'Manage contact', 'contact' => $contact,
                'contact_values' => Contacts::formValues($contact['data']), 'pending' => $pending]);
        }
        $listing = Contacts::listing($this->pdo, $actor, $page, $admin);
        return $this->render($response, 'contacts.twig', $data + $listing + ['page' => $page, 'paginate' => true,
            'contact' => ['id' => Util::uuid(), 'reseller_id' => $actor['id'], 'data' => Contacts::defaults(), 'registries' => []]]);
    }

    private function submitChecks(array $input): string
    {
        $key = $input['key'] ?? null;
        if (!is_string($key) || !Util::isUuid($key) || !is_string($input['domains'] ?? null) || strlen($input['domains']) > 15000) {
            throw new ApiException(422, 'invalid_check', 'Enter up to 50 ASCII domain names.');
        }
        $domains = preg_split('/[\s,]+/', trim($input['domains']), -1, PREG_SPLIT_NO_EMPTY);
        if (count($domains) < 1 || count($domains) > 50) {
            throw new ApiException(422, 'invalid_domains', 'Supply between 1 and 50 domain names.');
        }
        $hash = hash('sha256', Util::json($domains));
        if (isset($_SESSION['checks'][$key])) {
            if ($_SESSION['checks'][$key]['hash'] !== $hash) {
                throw new ApiException(409, 'idempotency_conflict', 'This form was already submitted with different domains. Reload the page.');
            }
            return $key;
        }
        $rows = PanelData::checkRoutes($this->pdo, $this->user['id'], $domains);
        $groups = [];
        foreach ($rows as $row) {
            if (isset($row['registry_id'])) { $groups[$row['registry_id']][] = $row['name']; }
        }
        $jobs = [];
        foreach ($groups as $registry => $names) {
            try {
                Access::domains($this->pdo, $registry, $this->user['id'], 'domain.check', ['domains' => $names]);
                $job = $this->api->check($_SESSION['api_token'], $registry, $names, 'check-' . hash('sha256', $key . ':' . $registry), count($domains) > 1);
                if (!is_string($job['job_uuid'] ?? null) || !Util::isUuid($job['job_uuid'])) {
                    throw new ApiException(502, 'invalid_check', 'The API did not return a check reference.');
                }
                if (in_array($job['status'] ?? '', ['succeeded', 'rejected', 'unknown'], true)) { $jobs[$job['job_uuid']] = $job; }
                foreach ($rows as &$row) {
                    if (($row['registry_id'] ?? null) === $registry) { $row['job_uuid'] = $job['job_uuid']; }
                }
                unset($row);
            } catch (ApiException $e) {
                foreach ($rows as &$row) {
                    if (($row['registry_id'] ?? null) === $registry) { $row['status'] = 'Failed'; $row['reason'] = $e->getMessage(); }
                }
                unset($row);
            }
        }
        $_SESSION['checks'][$key] = ['hash' => $hash, 'rows' => $rows, 'jobs' => $jobs];
        $_SESSION['checks'] = array_slice($_SESSION['checks'], -10, null, true);
        return $key;
    }

    private function checkRows(mixed $key): array
    {
        if (!is_string($key) || !isset($_SESSION['checks'][$key])) {
            throw new ApiException(404, 'check_not_found', 'This batch is no longer in your session. Individual checks remain in check history.');
        }
        $rows = $_SESSION['checks'][$key]['rows'];
        $jobs = $_SESSION['checks'][$key]['jobs'] ?? [];
        foreach ($rows as &$row) {
            if (!isset($row['job_uuid'])) { continue; }
            $id = $row['job_uuid'];
            if (!isset($jobs[$id])) {
                try { $jobs[$id] = $this->api->job($_SESSION['api_token'], $id); }
                catch (ApiException $e) {
                    $retryable = $e->httpStatus >= 500 || in_array($e->httpStatus, [408, 429], true);
                    $jobs[$id] = ['status' => $retryable ? 'pending' : 'failed', 'retryable' => $retryable,
                        'result' => ['error' => $e->getMessage()]];
                }
            }
            $job = $jobs[$id];
            $row['retryable'] = $job['retryable'] ?? false;
            if (in_array($job['status'] ?? '', ['succeeded', 'rejected', 'unknown'], true)) { $_SESSION['checks'][$key]['jobs'][$id] = $job; }
            $row['status'] = ucfirst($job['status'] ?? 'unknown');
            $row['reason'] = $job['result']['error'] ?? $job['result']['msg'] ?? $job['result']['message'] ?? '';
            if (!is_string($row['reason'])) { $row['reason'] = ''; }
            if (($job['status'] ?? '') !== 'succeeded') { continue; }
            $row['status'] = 'No result';
            foreach ($job['result']['domains'] ?? [] as $domain) {
                if (strtolower($domain['name'] ?? '') !== $row['name']) { continue; }
                $available = $domain['avail'] ?? null;
                if (in_array($available, [true, 1, '1', 'true'], true)) { $row['status'] = 'Available'; }
                elseif (in_array($available, [false, 0, '0', 'false'], true)) { $row['status'] = 'Unavailable'; }
                $row['reason'] = is_string($domain['reason'] ?? null) ? $domain['reason'] : '';
                $row['premium'] = $domain['premium'] ?? null;
                if (isset($domain['tmch_notice'])) {
                    $row['tmch_url'] = '/tmch?check=' . rawurlencode($id);
                } elseif (isset($domain['tmch_error'])) {
                    $row['reason'] = $domain['tmch_error'];
                } elseif (!empty($domain['tmch_required'])) {
                    $row['reason'] = 'Run a single-domain check to read the trademark claims notice.';
                }
                break;
            }
        }
        unset($row);
        return $rows;
    }

    private function reseller(ResponseInterface $response, string $path, int $page, array $query = []): ResponseInterface
    {
        $id = $this->user['id'];
        $offset = ($page - 1) * 50;
        $data = ['page' => $page, 'path' => $path];
        switch ($path) {
            case '/':
                $data += ['title' => 'Dashboard', 'jobs' => PanelData::rows($this->pdo,
                    "SELECT j.id, j.command, j.status, j.price, j.currency, j.created_at FROM epp_jobs j WHERE j.reseller_id = ? AND NOT " . SelfService::BACKGROUND_JOB_SQL . " ORDER BY j.created_at DESC LIMIT 10", [$id]),
                    'counts' => PanelData::rows($this->pdo, 'SELECT object_type, COUNT(*) AS total FROM object_ownership WHERE reseller_id = ? AND active = 1 GROUP BY object_type', [$id])];
                return $this->render($response, 'dashboard.twig', $data);
            case '/jobs':
                $filters = array_intersect_key($query, array_flip(['status', 'command', 'registry_uuid', 'source'])) + ['source' => 'requested'];
                $listing = SelfService::listing($this->pdo, $id, 'jobs', $filters + ['limit' => 50, 'offset' => $offset]);
                return $this->render($response, 'jobs.twig', $data + ['title' => $this->labels['job_history'], 'rows' => $listing['data'],
                    'paginate' => true, 'next' => $listing['pagination']['has_more'], 'filters' => $filters,
                    'query' => http_build_query($filters), 'commands' => array_column(CommandCatalog::all(), 'command'),
                    'statuses' => ['queued', 'processing', 'succeeded', 'rejected', 'unknown', 'pending']]);
            case '/account':
                return $this->render($response, 'account.twig', $data + ['title' => $this->labels['account'],
                    'account' => PanelData::rows($this->pdo, 'SELECT id, username, display_name, company, email, phone, address, country_code, company_number, vat_number, billing_email, billing_city, billing_postcode, invoice_tax_mode, invoice_vat_rate, invoice_tax_note, auto_renew_domains, renewal_reminders, role, status, currency, created_at FROM resellers WHERE id = ?', [$id])[0] ?? [],
                    'can_disable_reminders' => DomainRenewals::accountCanDisableReminders($this->user),
                    'access' => PanelData::access($this->pdo, $id),
                    'access_columns' => ['registry' => 'Registry', 'registry_id' => 'UUID', 'profile' => 'Profile', 'registry_enabled' => 'Registry enabled', 'access_enabled' => 'Access enabled',
                        'tld' => 'TLD', 'tld_enabled' => 'TLD enabled', 'permitted' => 'TLD permitted']]);
            case '/access':
                return $this->redirect($response, '/account');
            case '/prices':
                $groups = [];
                foreach (PanelData::prices($this->pdo, $id) as $price) {
                    $key = $price['registry_id'] . ':' . $price['tld'];
                    $groups[$key]['registry'] = $price['registry'];
                    $groups[$key]['tld'] = $price['tld'];
                    if ($price['command'] === 'domain.restore') { $groups[$key]['restore'] = $price; }
                    else { $groups[$key]['terms'][(int) $price['period']][$price['command']] = $price; }
                }
                foreach ($groups as &$group) { if (isset($group['terms'])) { ksort($group['terms']); } }
                unset($group);
                return $this->render($response, 'prices.twig', $data + ['title' => $this->labels['prices'], 'price_groups' => $groups]);
            case '/wallet':
                $data += ['title' => $this->labels['wallet_title'], 'rows' => PanelData::rows($this->pdo,
                    "SELECT kind, available_delta, held_delta, available_after, held_after, currency, description, created_at FROM ledger_entries WHERE reseller_id = ? ORDER BY created_at DESC, id DESC LIMIT 51 OFFSET {$offset}", [$id]),
                    'columns' => ['kind' => 'Type', 'available_delta' => 'Available change', 'held_delta' => 'Held change', 'available_after' => 'Available after', 'held_after' => 'Held after', 'currency' => 'Currency', 'description' => 'Description', 'created_at' => 'Date'],
                    'deposits' => PanelData::rows($this->pdo, 'SELECT id, client_reference, amount, currency, status, created_at FROM deposit_requests WHERE reseller_id = ? ORDER BY created_at DESC LIMIT 50', [$id]), 'deposit_reference' => Util::uuid(), 'paginate' => true,
                    'stripe_enabled' => StripeGateway::enabled(),
                    'payments' => PanelData::rows($this->pdo, 'SELECT id, order_id, amount, currency, status, created_at
                        FROM wallet_payments WHERE reseller_id = ? ORDER BY created_at DESC, id DESC LIMIT 25', [$id])];
                break;

            case '/checks':
                $results = isset($query['batch']) ? $this->checkRows($query['batch']) : [];
                $pending = array_filter($results, fn ($row) => in_array($row['status'], ['Queued', 'Processing', 'Pending'], true)) !== [];
                if (($query['format'] ?? '') === 'json') {
                    $response->getBody()->write(Util::json(['rows' => $results, 'pending' => $pending,
                        'retryable' => array_filter($results, fn ($row) => $row['retryable'] ?? false) !== []]));
                    return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
                }
                return $this->render($response, 'checks.twig', $data + ['title' => 'Domain availability', 'key' => Util::uuid(),
                    'access' => PanelData::access($this->pdo, $id), 'batch' => $query['batch'] ?? null,
                    'results' => $results, 'pending' => $pending, 'retail_checkout' => Domains::checkoutEnabled($this->user),
                    'jobs' => PanelData::rows($this->pdo, "SELECT id AS check_id, status, price, currency, created_at FROM epp_jobs WHERE reseller_id = ? AND command = 'domain.check' ORDER BY created_at DESC LIMIT 50", [$id])]);
            default:
                throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        return $this->render($response, 'table.twig', $this->pagination($data));
    }

    private function registryConfig(string $id): array
    {
        $row = PanelData::rows($this->pdo,'SELECT config_nonce, config_cipher FROM registries WHERE id = ?',[$id])[0];
        return json_decode(Crypto::decrypt($row['config_nonce'],$row['config_cipher'],'registry-config:'.$id),true,64,JSON_THROW_ON_ERROR);
    }

    private function registryPage(ResponseInterface $response, array $registry, string $view, int $page, string $path): ResponseInterface
    {
        $offset = ($page - 1) * 50;
        $id = $registry['id'];
        $sql = match ($view) {
            'edit' => 'SELECT rr.reseller_id, u.username, rr.enabled FROM reseller_registries rr JOIN resellers u ON u.id = rr.reseller_id WHERE rr.registry_id = ? ORDER BY u.username',
            'tlds' => 'SELECT tld, enabled, signup_public, use_tmch, has_premiums, fee_version, premium_markup FROM registry_tlds WHERE registry_id = ? ORDER BY tld',
            'permissions' => 'SELECT rt.reseller_id, u.username, rt.tld, rt.enabled FROM reseller_tlds rt JOIN resellers u ON u.id = rt.reseller_id WHERE rt.registry_id = ? ORDER BY u.username, rt.tld',
        };
        $data = ['title' => match ($view) { 'edit' => 'Manage registry: ', 'tlds' => 'TLDs: ', 'permissions' => 'TLD permissions: ' } . $registry['name'],
            'section' => 'registries', 'registry' => $registry, 'view' => $view, 'page' => $page, 'path' => $path, 'paginate' => true,
            'rows' => PanelData::rows($this->pdo, $sql . " LIMIT 51 OFFSET {$offset}", [$id]),
            'profiles' => RegistryForm::profiles(),
            'resellers' => $view === 'permissions'
                ? PanelData::rows($this->pdo, 'SELECT u.id, u.username, rr.enabled FROM resellers u JOIN reseller_registries rr ON rr.reseller_id = u.id WHERE rr.registry_id = ? ORDER BY u.username', [$id])
                : PanelData::rows($this->pdo, 'SELECT id, username FROM resellers ORDER BY username LIMIT 500'),
            'tlds' => PanelData::rows($this->pdo, 'SELECT tld FROM registry_tlds WHERE registry_id = ? ORDER BY tld', [$id])];
        if ($view === 'edit') {
            $data['registry_form'] = RegistryForm::fields($this->registryConfig($id));
            $response = $response->withHeader('Cache-Control','private, no-store');
        }
        return $this->render($response, 'registry.twig', $this->pagination($data));
    }

    private function admin(ResponseInterface $response, string $section, int $page): ResponseInterface
    {
        $offset = ($page - 1) * 50;
        [$sql, $columns] = match ($section) {
            'resellers' => ['SELECT r.id AS account_id, r.username, r.display_name, r.company, r.email, r.role, r.status, r.currency, w.available_balance, w.held_balance FROM resellers r JOIN wallets w ON w.reseller_id = r.id ORDER BY r.username',
                ['account_id' => $this->labels['account_role'], 'display_name' => 'Name', 'company' => 'Company', 'email' => 'Email', 'role' => 'Role', 'status' => 'Status', 'currency' => 'Currency', 'available_balance' => 'Available', 'held_balance' => 'Held']],
            'registries' => ['SELECT id, name, profile, enabled FROM registries ORDER BY name', ['id' => 'UUID', 'name' => 'Registry', 'profile' => 'Profile', 'enabled' => 'Enabled']],
            'prices' => ['', []],
            'deposits' => ['SELECT d.id, r.username, d.amount, d.currency, d.status, d.client_reference, d.created_at, d.decided_at FROM deposit_requests d JOIN resellers r ON r.id = d.reseller_id ORDER BY d.created_at DESC, d.id DESC',
                ['id' => 'UUID', 'username' => $this->labels['account_role'], 'amount' => 'Amount', 'currency' => 'Currency', 'status' => 'Status', 'client_reference' => 'Reference', 'created_at' => 'Date', 'decided_at' => 'Decided']],
            'jobs' => ["SELECT CASE WHEN " . Transfers::DISCOVERY_SQL . " THEN 'Automatic transfer check' WHEN " . DomainRenewals::EXPIRY_REFRESH_SQL . " THEN 'Automatic expiry refresh' ELSE 'Customer request' END AS source, j.id AS admin_job_id, r.username, g.name AS registry, j.command, j.status, j.price, j.currency, j.created_at FROM epp_jobs j JOIN resellers r ON r.id = j.reseller_id JOIN registries g ON g.id = j.registry_id ORDER BY j.created_at DESC, j.id DESC",
                ['admin_job_id' => 'UUID / details', 'source' => 'Source', 'username' => $this->labels['account_role'], 'registry' => 'Registry', 'command' => 'Command', 'status' => 'Status', 'price' => 'Price', 'currency' => 'Currency', 'created_at' => 'Date']],
            'ownership' => ['SELECT registry_id, reseller_id, object_type, object_name, active, domain_state, job_id FROM object_ownership ORDER BY registry_id, object_type, object_name',
                ['registry_id' => 'Registry UUID', 'reseller_id' => $this->labels['account_uuid'], 'object_type' => 'Type', 'object_name' => 'Object', 'active' => 'Ownership confirmed', 'domain_state' => 'Domain state', 'job_id' => 'Pending job']],
        };
        $title = match ($section) {
            'resellers' => $this->labels['accounts'],
            'prices' => $this->labels['prices'],
            'jobs' => $this->labels['admin_jobs'],
            default => 'Manage ' . $section,
        };
        $data = ['title' => $title, 'section' => $section, 'page' => $page, 'path' => '/admin/' . $section,
            'rows' => $section === 'prices' ? PanelData::adminPriceGroups($this->pdo, 51, $offset) : PanelData::rows($this->pdo, $sql . " LIMIT 51 OFFSET {$offset}"), 'columns' => $columns, 'paginate' => true,
            'resellers' => PanelData::rows($this->pdo, 'SELECT id, username FROM resellers ORDER BY username LIMIT 500'),
            'registries' => PanelData::rows($this->pdo, $section === 'registries'
                ? 'SELECT id, name, profile FROM registries ORDER BY name'
                : 'SELECT id, name FROM registries ORDER BY name LIMIT 500'),
            'profiles' => RegistryForm::profiles(), 'commands' => array_column(CommandCatalog::all(), 'command')];
        if ($section === 'registries') { $data['registry_form'] = RegistryForm::fields(); }
        if ($section === 'prices') {
            $data['price_operations'] = CommandCatalog::priceOperations();
            $data['price_zones'] = PanelData::rows($this->pdo, 'SELECT t.registry_id, t.tld, r.name AS registry FROM registry_tlds t JOIN registries r ON r.id = t.registry_id ORDER BY r.name, t.tld');
        }
        return $this->render($response, 'admin.twig', $this->pagination($data));
    }

    private function pagination(array $data): array
    {
        $data['next'] = ($data['paginate'] ?? false) && count($data['rows']) > 50;
        if ($data['next']) {
            array_pop($data['rows']);
        }
        return $data;
    }

    private function page(ServerRequestInterface $request): int
    {
        $value = $request->getQueryParams()['page'] ?? '1';
        return is_scalar($value) ? min(10000, max(1, (int) $value)) : 1;
    }

    private function render(ResponseInterface $response, string $template, array $data): ResponseInterface
    {
        if (in_array($template, ['contacts.twig', 'contact.twig', 'account_edit.twig', 'billing.twig'], true)) {
            $countries = array_column((new \League\ISO3166\ISO3166())->all(), 'name', 'alpha2');
            asort($countries, SORT_NATURAL | SORT_FLAG_CASE);
            $data['countries'] = $countries;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $this->view->render($response, $template, $data + ['user' => $this->user, 'csrf' => $_SESSION['csrf'] ?? '', 'flash' => $flash, 'request_path' => $this->requestPath, 'labels' => $this->labels, 'account_email_enabled' => PanelAccounts::emailAvailable(),
            'registrar_mode' => Config::get('PLATFORM_MODE') === 'registrar',
            'registration_lookup_enabled' => RegistrationLookup::protocols() !== [],
            'registrant_contact_enabled' => RegistrantContact::available(),
            'mosapi_enabled' => MosapiMonitor::enabled()]);
    }

    private function redirect(ResponseInterface $response, string $path): ResponseInterface
    {
        return $response->withHeader('Location', $path)->withStatus(303);
    }
}
