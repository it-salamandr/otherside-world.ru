<?php


ini_set('session.save_path', '/tmp/php_sess/sites/66708');
ini_set('session.name', 'PHPSESSID');
ini_set('session.serialize_handler', 'php');
ini_set('session.save_handler', 'files');

echo json_encode([
    'php_version'       => PHP_VERSION,
    'session_name'      => session_name(),
    'session_handler'   => ini_get('session.save_handler'),
    'session_path'      => session_save_path(),
    'serialize_handler' => ini_get('session.serialize_handler'),
]);
exit;

//web {"php_version":"8.5.14","session_name":"PHPSESSID","session_handler":"files","session_path":"\/tmp\/php_sess\/sites\/66708","serialize_handler":"php"}
//cli {"php_version":"8.2.37","session_name":"PHPSESSID","session_handler":"files","session_path":"\/tmp\/php_sess","serialize_handler":"php"}