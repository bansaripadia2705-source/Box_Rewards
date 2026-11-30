<?php
declare(strict_types=1);
// Usage: php bin/set_admin.php new@email.com NewStrongPassword   (changes the first admin's login)
require __DIR__ . '/../src/bootstrap.php';
[$_, $email, $pass] = $argv + [null, null, null];
if (!$email || !$pass || strlen($pass) < 10 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php bin/set_admin.php valid@email.com PasswordOfAtLeast10Chars\n"); exit(1);
}
$db = app_db();
$id = $db->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn();
if ($id) {
    $db->prepare('UPDATE users SET email = ?, password_hash = ? WHERE id = ?')->execute([strtolower($email), password_hash($pass, PASSWORD_DEFAULT), $id]);
} else {
    $db->prepare("INSERT INTO users (email,name,password_hash,role,created_at) VALUES (?,?,?,?,?)")
       ->execute([strtolower($email), 'Factory Owner', password_hash($pass, PASSWORD_DEFAULT), 'admin', Loyalty::now()]);
}
echo "Admin login set to $email\n";
