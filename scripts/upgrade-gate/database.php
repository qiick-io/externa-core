<?php

declare(strict_types=1);

// The runner creates a fresh, random database on a local server for each network-engine case.
[, $operation, $engine, $database] = $argv;

if (! in_array($operation, ['create', 'drop'], true)
    || ! in_array($engine, ['mysql', 'pgsql'], true)
    || ! preg_match('/^externa_gate_[0-9a-f]{16}$/D', $database)
    || ! ctype_digit((string) getenv('DB_PORT'))) {
    throw new InvalidArgumentException('Expected an isolated upgrade gate database on a local server.');
}

$maintenance = $engine === 'pgsql' ? ';dbname=postgres' : '';
$connection = new PDO($engine.':host=127.0.0.1;port='.getenv('DB_PORT').$maintenance, getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
$connection->exec(($operation === 'create' ? 'CREATE DATABASE ' : 'DROP DATABASE ').$database);
