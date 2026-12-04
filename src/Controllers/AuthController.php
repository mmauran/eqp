<?php
declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Response;

final class AuthController
{
    private const MAX_FAILURES = 5;
    private const LOCK_MINUTES = 15;

    public function __construct(private readonly App $app)
    {
    }

    public function form(): Response
    {
        return $this->app->user ? $this->app->redirect('/') : $this->app->view('login.twig', ['username' => '', 'error' => null]);
    }

    public function login(): Response
    {
        $db = $this->app->db;
        $username = $this->app->str('username');
        $password = (string)($this->app->post['password'] ?? '');
        $user = $db->one('SELECT * FROM users WHERE username = ? AND active = 1', [$username]);
        $locked = $user && $user['locked_until'] !== null && $user['locked_until'] > gmdate('Y-m-d H:i:s');

        // Always verify against some hash so response time doesn't reveal whether the account exists.
        $ok = password_verify($password, $user['password_hash'] ?? '$2y$12$' . str_repeat('a', 53));

        if (!$user || $locked || !$ok) {
            if ($user && !$locked) {
                $failures = $user['failed_logins'] + 1;
                $lock = $failures >= self::MAX_FAILURES;
                $db->update('users', $user['id'], [
                    'failed_logins' => $lock ? 0 : $failures,
                    'locked_until' => $lock ? gmdate('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null,
                ]);
                $this->app->audit('login_failed', 'user', $user['id'], [], $user['id']);
            }
            return $this->app->view('login.twig', [
                'username' => $username,
                'error' => 'Wrong username or password. After 5 failed tries an account is locked for 15 minutes.',
            ], 401);
        }

        $db->update('users', $user['id'], ['failed_logins' => 0, 'locked_until' => null]);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $this->app->session['uid'] = $user['id'];
        $this->app->session['seen'] = time();
        $this->app->session['pw'] = App::passwordMark($user);
        $this->app->session['csrf'] = bin2hex(random_bytes(32));
        $this->app->audit('login', 'user', $user['id'], [], $user['id']);
        return $this->app->redirect('/');
    }

    public function logout(): Response
    {
        $this->app->session = [];
        return $this->app->redirect('/login');
    }

    public function passwordForm(): Response
    {
        return $this->app->view('password.twig', ['error' => null]);
    }

    public function password(): Response
    {
        $user = $this->app->user;
        $current = (string)($this->app->post['current'] ?? '');
        $new = (string)($this->app->post['password'] ?? '');
        $error = match (true) {
            !password_verify($current, $user['password_hash']) => 'Current password is wrong.',
            strlen($new) < 10 => 'The new password needs at least 10 characters.',
            default => null,
        };
        if ($error !== null) {
            return $this->app->view('password.twig', ['error' => $error], 422);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $this->app->db->update('users', $user['id'], ['password_hash' => $hash]);
        $this->app->session['pw'] = App::passwordMark(['password_hash' => $hash]);
        $this->app->audit('password_changed', 'user', $user['id']);
        return $this->app->redirect('/', 'Password changed.');
    }
}
