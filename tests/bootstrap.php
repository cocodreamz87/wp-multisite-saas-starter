<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

putenv('STRIPE_SECRET_KEY');
putenv('STRIPE_WEBHOOK_SECRET');
unset(
	$_SERVER['STRIPE_SECRET_KEY'],
	$_SERVER['STRIPE_WEBHOOK_SECRET'],
	$_ENV['STRIPE_SECRET_KEY'],
	$_ENV['STRIPE_WEBHOOK_SECRET']
);

require dirname(__DIR__) . '/vendor/autoload.php';

function saas_sign(string $payload, string $secret, int $timestamp): string {
	$digest = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
	return 't=' . $timestamp . ',v1=' . $digest;
}
