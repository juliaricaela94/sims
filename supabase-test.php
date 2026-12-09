<?php
// Temporary connection test. Open only from this laptop.
ini_set('display_errors', '0');

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$localAddresses = ['127.0.0.1', '::1', '::ffff:127.0.0.1'];

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', $localAddresses, true)) {
    http_response_code(403);
    exit('Open this test using localhost on your laptop.');
}

if (!extension_loaded('pdo_pgsql')) {
    exit(
        "PostgreSQL support is not enabled.\n"
        . "Check extension=pdo_pgsql in php.ini and restart Apache."
    );
}

$passwordFile = 'C:/xampp/scenium-private/database-password.txt';

if (!is_readable($passwordFile)) {
    exit(
        "Password file was not found or could not be read.\n"
        . "Check: C:\\xampp\\scenium-private\\database-password.txt"
    );
}

// Remove only a trailing line break added by the text editor.
$password = rtrim(file_get_contents($passwordFile), "\r\n");

if ($password === '') {
    exit('The database password file is empty.');
}

$dsn = 'pgsql:host=aws-0-ap-northeast-1.pooler.supabase.com;'
     . 'port=5432;'
     . 'dbname=postgres;'
     . 'sslmode=require;'
     . 'connect_timeout=10';

try {
    $supabase = new PDO(
        $dsn,
        'postgres.pscztadgwfkomppbfmbs',
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    unset($password);

    $supabase->exec("SET TIME ZONE 'Asia/Manila'");

    // Read-only check of the imported Scenium records.
    $result = $supabase->query(
        'SELECT
            (SELECT COUNT(*) FROM scenium."user") AS users,
            (SELECT COUNT(*) FROM scenium.booking) AS bookings,
            (SELECT COUNT(*) FROM scenium.equipment_unit) AS equipment_units'
    )->fetch();

    echo "SUCCESS: PHP connected to Supabase!\n\n";
    echo "Users: " . $result['users'] . "\n";
    echo "Bookings: " . $result['bookings'] . "\n";
    echo "Equipment units: " . $result['equipment_units'] . "\n\n";
    echo "This test did not change any records.";

} catch (PDOException $error) {
    http_response_code(500);

    // Give a useful category without displaying credentials.
    $message = strtolower($error->getMessage());

    if (
        str_contains($message, 'password authentication failed') ||
        str_contains($message, 'authentication failed')
    ) {
        echo "Connection failed: database authentication failed.\n";
        echo "Check your database password and username.";
    } elseif (
        str_contains($message, 'could not translate host name') ||
        str_contains($message, 'name or service not known')
    ) {
        echo "Connection failed: the database hostname could not be resolved.\n";
        echo "Check your internet connection and the host address.";
    } elseif (
        str_contains($message, 'timeout') ||
        str_contains($message, 'timed out')
    ) {
        echo "Connection failed: the database connection timed out.\n";
        echo "Check your internet connection and Supabase project status.";
    } else {
        echo "The connection or database read failed.\n";
        echo "SQLSTATE: " . $error->getCode();
    }
}