<?php
declare(strict_types=1);

namespace App;

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\ContractController;
use App\Controllers\EquipmentController;
use App\Controllers\MaintenanceController;
use App\Controllers\PartController;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** Routing, authentication, permissions, CSRF. */
final class App
{
    public const IDLE_TIMEOUT = 30 * 60; // automatic logout after inactivity

    public readonly Environment $twig;
    public readonly Maintenance $maintenance;
    public readonly Contracts $contracts;
    public ?array $user = null;
    public array $query = [];
    public array $post = [];
    /** @var array<string,mixed> */
    public array $session = [];

    public function __construct(
        public readonly Db $db,
        private readonly string $root,
        public readonly string $base = '',
        public readonly string $timezone = 'Asia/Colombo',
    ) {
        $this->maintenance = new Maintenance($db, $timezone);
        $this->contracts = new Contracts($db, $this->maintenance);
        $this->twig = new Environment(new FilesystemLoader($root . '/templates'), ['strict_variables' => true]);
        $this->twig->addGlobal('base', $base);
        $this->twig->addGlobal('roles', Auth::ROLES);
        $this->twig->addGlobal('statuses', Controllers\EquipmentController::STATUSES);
        $this->twig->addFunction(new TwigFunction('can', fn(string $p) => Auth::can($this->user, $p)));
        $this->twig->addFunction(new TwigFunction('low_stock_count', fn() =>
            (int)$this->db->value('SELECT COUNT(*) FROM parts WHERE active = 1 AND quantity < min_quantity')));
        $this->twig->addFunction(new TwigFunction('due_counts', fn() => $this->maintenance->counts(Auth::wardScope($this->user))));
        $this->twig->addFunction(new TwigFunction('contract_counts', fn() => $this->contracts->counts()));
        $this->twig->addFilter(new TwigFilter('day', static fn(string $date) => (new \DateTimeImmutable($date))->format('j M Y')));
        $this->twig->addFilter(new TwigFilter('localtime', fn(string $utc) =>
            (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($this->timezone))->format('j M Y, H:i')));
    }

    public function handle(string $method, string $path, array $query, array $post, array &$session, ?int $now = null): Response
    {
        $now ??= time();
        $this->session = &$session;
        $this->query = $query;
        $this->post = $post;
        $this->user = null;
        $this->session['csrf'] ??= bin2hex(random_bytes(32));
        try {
            $this->loadUser($now);
            if ($method === 'POST' && !hash_equals($this->session['csrf'], $this->str('_csrf'))) {
                throw new HttpError(403, 'Your session expired. Reload the page and try again.');
            }
            return $this->dispatch($method, $path);
        } catch (HttpError $e) {
            return $this->view('error.twig', ['status' => $e->status, 'message' => $e->getMessage()], $e->status);
        }
    }

    private function loadUser(int $now): void
    {
        $uid = $this->session['uid'] ?? null;
        if ($uid === null) {
            return;
        }
        // Read from the database every time, so deactivation and role changes apply immediately.
        $user = $this->db->one('SELECT * FROM users WHERE id = ? AND active = 1', [$uid]);
        $idle = $now - ($this->session['seen'] ?? 0) > self::IDLE_TIMEOUT;
        if (!$user || $idle || ($this->session['pw'] ?? '') !== self::passwordMark($user)) {
            unset($this->session['uid'], $this->session['seen'], $this->session['pw']);
            if ($idle) {
                $this->session['flash'] = 'You were signed out after 30 minutes of inactivity.';
            }
            return;
        }
        $this->session['seen'] = $now;
        $this->user = $user;
    }

    /** Changes when the password changes, which signs out that user's other sessions. */
    public static function passwordMark(array $user): string
    {
        return hash('sha256', $user['password_hash']);
    }

    private function dispatch(string $method, string $path): Response
    {
        $auth = new AuthController($this);
        $equipment = new EquipmentController($this);
        $admin = new AdminController($this);
        $parts = new PartController($this);
        $contracts = new ContractController($this);
        $maintenance = new MaintenanceController($this, $equipment);

        // [method, pattern, handler, required permission | 'user' (any signed in) | null (public)]
        $routes = [
            ['GET',  '/login', $auth->form(...), null],
            ['POST', '/login', $auth->login(...), null],
            ['POST', '/logout', $auth->logout(...), 'user'],
            ['GET',  '/password', $auth->passwordForm(...), 'user'],
            ['POST', '/password', $auth->password(...), 'user'],
            ['GET',  '/', $equipment->index(...), 'equipment.view'],
            ['GET',  '/equipment/new', $equipment->create(...), 'equipment.manage'],
            ['POST', '/equipment/new', $equipment->store(...), 'equipment.manage'],
            ['GET',  '/equipment/(\d+)', $equipment->show(...), 'equipment.view'],
            ['GET',  '/equipment/(\d+)/edit', $equipment->edit(...), 'equipment.manage'],
            ['POST', '/equipment/(\d+)/edit', $equipment->update(...), 'equipment.manage'],
            ['POST', '/equipment/(\d+)/transfer', $equipment->transfer(...), 'equipment.manage'],
            ['POST', '/equipment/(\d+)/status', $equipment->status(...), 'equipment.status'],
            ['GET',  '/maintenance', $maintenance->index(...), 'maintenance.view'],
            ['POST', '/equipment/(\d+)/schedule', $maintenance->schedule(...), 'maintenance.manage'],
            ['GET',  '/equipment/(\d+)/maintenance', $maintenance->form(...), 'maintenance.manage'],
            ['POST', '/equipment/(\d+)/maintenance', $maintenance->store(...), 'maintenance.manage'],
            ['POST', '/settings/reminders', $admin->saveReminders(...), 'settings.manage'],
            ['GET',  '/contracts', $contracts->index(...), 'contracts.view'],
            ['GET',  '/contracts/new', $contracts->form(...), 'contracts.manage'],
            ['POST', '/contracts/new', $contracts->save(...), 'contracts.manage'],
            ['GET',  '/contracts/(\d+)', $contracts->show(...), 'contracts.view'],
            ['GET',  '/contracts/(\d+)/edit', $contracts->form(...), 'contracts.manage'],
            ['POST', '/contracts/(\d+)/edit', $contracts->save(...), 'contracts.manage'],
            ['POST', '/contracts/(\d+)/(add|remove)', $contracts->cover(...), 'contracts.manage'],
            ['GET',  '/parts', $parts->index(...), 'parts.view'],
            ['GET',  '/parts/new', $parts->form(...), 'parts.manage'],
            ['POST', '/parts/new', $parts->save(...), 'parts.manage'],
            ['GET',  '/parts/(\d+)', $parts->show(...), 'parts.view'],
            ['GET',  '/parts/(\d+)/edit', $parts->form(...), 'parts.manage'],
            ['POST', '/parts/(\d+)/edit', $parts->save(...), 'parts.manage'],
            ['POST', '/parts/(\d+)/(receipt|issue|adjustment)', $parts->move(...), 'parts.manage'],
            ['POST', '/parts/(\d+)/(use)', $parts->move(...), 'parts.use'],
            ['GET',  '/users', $admin->users(...), 'users.manage'],
            ['GET',  '/users/new', $admin->userForm(...), 'users.manage'],
            ['POST', '/users/new', $admin->saveUser(...), 'users.manage'],
            ['GET',  '/users/(\d+)', $admin->userForm(...), 'users.manage'],
            ['POST', '/users/(\d+)', $admin->saveUser(...), 'users.manage'],
            ['GET',  '/settings', $admin->settings(...), 'settings.manage'],
            ['POST', '/settings/(wards|categories)', $admin->saveSetting(...), 'settings.manage'],
            ['GET',  '/audit', $admin->audit(...), 'audit.view'],
        ];

        foreach ($routes as [$m, $pattern, $handler, $permission]) {
            if ($m !== $method || !preg_match('#^' . $pattern . '$#', $path, $match)) {
                continue;
            }
            if ($permission !== null) {
                if ($this->user === null) {
                    return $this->redirect('/login');
                }
                if ($permission !== 'user' && !Auth::can($this->user, $permission)) {
                    throw new HttpError(403, 'Your role does not allow this.');
                }
            }
            return $handler(...array_slice($match, 1));
        }
        throw new HttpError(404, 'Page not found.');
    }

    public function view(string $template, array $vars = [], int $status = 200): Response
    {
        $flash = $this->session['flash'] ?? null;
        unset($this->session['flash']);
        $html = $this->twig->render($template, $vars + ['user' => $this->user, 'csrf' => $this->session['csrf'], 'flash' => $flash]);
        return new Response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public function redirect(string $path, ?string $flash = null): Response
    {
        if ($flash !== null) {
            $this->session['flash'] = $flash;
        }
        return new Response('', 303, ['Location' => $this->base . $path]);
    }

    public function str(string $key, bool $fromQuery = false): string
    {
        $v = ($fromQuery ? $this->query : $this->post)[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    public function audit(string $action, string $entity, ?int $id, array $changes = [], ?int $userId = null): void
    {
        $this->db->insert('audit_log', [
            'user_id' => $userId ?? $this->user['id'] ?? null,
            'action' => $action, 'entity' => $entity, 'entity_id' => $id,
            'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array<string,array{0:mixed,1:mixed}> field => [old, new] */
    public static function diff(array $old, array $new): array
    {
        $changes = [];
        foreach ($new as $key => $value) {
            if ((string)($old[$key] ?? '') !== (string)($value ?? '')) {
                $changes[$key] = [$old[$key] ?? null, $value];
            }
        }
        return $changes;
    }
}
