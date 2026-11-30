<?php
declare(strict_types=1);
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Loyalty.php';

Env::load(__DIR__ . '/../.env');

function app_db(): PDO { static $db; return $db ??= Db::connect(); }

function app_loyalty(): Loyalty
{
    static $l;
    return $l ??= new Loyalty(
        app_db(),
        Env::get('CODE_PEPPER', ''),
        (int)Env::get('MAX_FAILED_ATTEMPTS', '5'),
        (int)Env::get('LOCKOUT_MINUTES', '15'),
        (int)Env::get('DAILY_REDEEM_LIMIT', '20'),
    );
}
