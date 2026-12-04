<?php
declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Auth;
use App\HttpError;
use App\Response;

final class AdminController
{
    public function __construct(private readonly App $app)
    {
    }

    public function users(): Response
    {
        return $this->app->view('admin/users.twig', [
            'users' => $this->app->db->all('SELECT u.*, w.name AS ward FROM users u LEFT JOIN wards w ON w.id = u.ward_id ORDER BY u.active DESC, u.name'),
        ]);
    }

    public function userForm(?string $id = null): Response
    {
        $account = $id === null ? null : $this->findUser((int)$id);
        return $this->renderUser($account, $account ?? ['name' => '', 'username' => '', 'email' => '', 'role' => 'ward', 'ward_id' => null, 'active' => 1]);
    }

    public function saveUser(?string $id = null): Response
    {
        $app = $this->app;
        $account = $id === null ? null : $this->findUser((int)$id);
        $role = $app->str('role');
        $data = [
            'name' => $app->str('name'),
            'username' => $app->str('username'),
            'email' => $app->str('email') ?: null,
            'role' => $role,
            'ward_id' => $role === 'ward' ? ((int)$app->str('ward_id') ?: null) : null,
            'active' => $account === null || $app->str('active') === '1' ? 1 : 0,
        ];
        $password = (string)($app->post['password'] ?? '');

        $errors = [];
        if ($data['name'] === '') {
            $errors['name'] = 'Name is required.';
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $data['username'])) {
            $errors['username'] = 'Use 3–50 letters, numbers, dots, dashes or underscores.';
        } elseif ($app->db->one('SELECT 1 FROM users WHERE username = ? AND id <> ?', [$data['username'], $account['id'] ?? 0])) {
            $errors['username'] = 'That username is taken.';
        }
        if ($data['email'] !== null && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        } elseif ($app->db->one('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$data['email'], $account['id'] ?? 0])) {
            $errors['email'] = 'That email already has an account.';
        }
        if (!isset(Auth::ROLES[$role])) {
            $errors['role'] = 'Choose a role.';
        }
        if ($role === 'ward' && !$app->db->one('SELECT 1 FROM wards WHERE id = ?', [$data['ward_id']])) {
            $errors['ward_id'] = 'Ward staff need a ward.';
        }
        if (($account === null || $password !== '') && strlen($password) < 10) {
            $errors['password'] = 'Use at least 10 characters.';
        }
        // Stops the last admin from locking everyone out.
        if ($account && (int)$account['id'] === (int)$app->user['id'] && ($role !== 'admin' || !$data['active'])) {
            $errors['role'] = 'You cannot remove your own admin access.';
        }
        if ($errors) {
            return $this->renderUser($account, $data, $errors);
        }

        $changes = App::diff($account ?? [], $data);
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $changes['password'] = [null, 'set'];
            $data += ['failed_logins' => 0, 'locked_until' => null];
        }
        if ($account === null) {
            $userId = $app->db->insert('users', $data);
            $app->audit('create', 'user', $userId, $changes);
        } else {
            $app->db->update('users', $account['id'], $data);
            $app->audit('update', 'user', $account['id'], $changes);
            if ($password !== '' && (int)$account['id'] === (int)$app->user['id']) {
                $app->session['pw'] = App::passwordMark($data);
            }
        }
        return $app->redirect('/users', 'User saved.');
    }

    public function settings(): Response
    {
        return $this->app->view('admin/settings.twig', ['reminder_days' => $this->app->maintenance->reminderDays(), 'contract_reminder_days' => $this->app->contracts->reminderDays(), 'groups' => [
            'wards' => ['title' => 'Wards', 'rows' => $this->app->db->all('SELECT * FROM wards ORDER BY name')],
            'categories' => ['title' => 'Equipment categories', 'rows' => $this->app->db->all('SELECT * FROM categories ORDER BY name')],
        ]]);
    }

    /** Add (no id) or rename. The table name is limited to two values by the route pattern. */
    public function saveSetting(string $table): Response
    {
        $db = $this->app->db;
        $id = (int)$this->app->str('id');
        $name = $this->app->str('name');
        if ($name === '' || mb_strlen($name) > 80) {
            return $this->app->redirect('/settings', 'Enter a name of up to 80 characters.');
        }
        if ($db->one("SELECT 1 FROM $table WHERE name = ? AND id <> ?", [$name, $id])) {
            return $this->app->redirect('/settings', "“{$name}” already exists.");
        }
        $entity = $table === 'wards' ? 'ward' : 'category';
        if ($id === 0) {
            $this->app->audit('create', $entity, $db->insert($table, ['name' => $name]), ['name' => [null, $name]]);
        } else {
            $old = $db->one("SELECT * FROM $table WHERE id = ?", [$id]) ?? throw new HttpError(404, 'Not found.');
            $db->update($table, $id, ['name' => $name]);
            $this->app->audit('update', $entity, $id, App::diff($old, ['name' => $name]));
        }
        return $this->app->redirect('/settings', 'Saved.');
    }

    public function saveReminders(): Response
    {
        $current = [
            'reminder_days' => [$this->app->maintenance->reminderDays(), 180],
            'contract_reminder_days' => [$this->app->contracts->reminderDays(), 365],
        ];
        $new = [];
        foreach ($current as $name => [, $max]) {
            if (!isset($this->app->post[$name])) {
                continue;
            }
            $days = $this->app->str($name);
            if (!preg_match('/^\d{1,3}$/', $days) || $days < 1 || $days > $max) {
                return $this->app->redirect('/settings', "Enter 1 to $max days.");
            }
            $new[$name] = (int)$days;
        }
        $changes = App::diff(array_map(static fn($c) => $c[0], $current), $new);
        foreach (array_keys($changes) as $name) {
            $this->app->db->exec('INSERT INTO app_settings (name, value) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET value = excluded.value', [$name, $new[$name]]);
        }
        if ($changes) {
            $this->app->audit('update', 'setting', null, $changes);
        }
        return $this->app->redirect('/settings', 'Saved.');
    }

    public function audit(): Response
    {
        $page = max(1, (int)$this->app->str('page', true));
        $rows = $this->app->db->all('SELECT a.*, u.name AS user_name FROM audit_log a
            LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 51 OFFSET ' . (($page - 1) * 50));
        $more = count($rows) > 50;
        $rows = array_map(static fn($r) => ['changes' => json_decode($r['changes'], true)] + $r, array_slice($rows, 0, 50));
        return $this->app->view('admin/audit.twig', ['rows' => $rows, 'page' => $page, 'more' => $more]);
    }

    private function findUser(int $id): array
    {
        return $this->app->db->one('SELECT * FROM users WHERE id = ?', [$id]) ?? throw new HttpError(404, 'User not found.');
    }

    private function renderUser(?array $account, array $values, array $errors = []): Response
    {
        return $this->app->view('admin/user_form.twig', [
            'account' => $account, 'values' => $values, 'errors' => $errors,
            'wards' => $this->app->db->all('SELECT * FROM wards ORDER BY name'),
        ], $errors ? 422 : 200);
    }
}
