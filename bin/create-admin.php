<?php
declare(strict_types=1);

// Usage: php bin/create-admin.php username "Full name" [password]   (generates a password if none given)
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

[, $username, $name, $password] = $argv + [null, null, null, null];
if (!$username || !$name || !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
    fwrite(STDERR, "Usage: php bin/create-admin.php username \"Full name\" [password]\n");
    exit(1);
}
$db = new App\Db($root . '/storage/app.sqlite', $root . '/schema.sql');
if ($db->one('SELECT 1 FROM users WHERE username = ?', [$username])) {
    fwrite(STDERR, "That username already exists.\n");
    exit(1);
}
$generated = $password === null;
$password ??= rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
$db->insert('users', ['name' => $name, 'username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'role' => 'admin']);
echo "Admin created: $username\n";
if ($generated) {
    echo "Password: $password\n";
}
if (strlen($password) < 10) {
    echo "Warning: weak password, for local development only.\n";
}
