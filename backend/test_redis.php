<?php

declare(strict_types=1);
$redis = new Redis;
$redis->connect('redis_cluster', 6379);
$pass = file_get_contents('/run/secrets/redis_password');
var_dump($redis->auth(['default', trim($pass)]));
var_dump($redis->ping());
