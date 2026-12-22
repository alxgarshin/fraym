<?php

/*
 * This file is part of the Fraym package.
 *
 * (c) Alex Garshin <alxgarshin@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

use Fraym\BaseObject\CurrentUser;
use Fraym\Container;
use Fraym\Proxy\{CacheProxy, CurrentUserProxy, DatabaseProxy};
use Fraym\Service\CacheService;

require dirname(__DIR__) . '/vendor/autoload.php';

$_ENV['PROJECT_HASH_WORD'] = $_ENV['PROJECT_HASH_WORD'] ?? 'test-pepper-secret-hash-word';
$_ENV['APP_ENV'] = 'TEST';
$_ENV['COOKIE_PATH'] = $_ENV['COOKIE_PATH'] ?? '';

if (!defined('ABSOLUTE_PATH')) {
    define('ABSOLUTE_PATH', 'https://fraym.test');
}

/** Tests that need files create and remove this directory themselves */
if (!defined('INNER_PATH')) {
    define('INNER_PATH', sys_get_temp_dir() . '/fraym-tests-' . getmypid() . '/');
}

/** Constants that Kernel::init() parses in prod: global ApiParam parameters read from them */
if (!defined('PAGE')) {
    define('PAGE', 0);
}

if (!defined('ACTION')) {
    define('ACTION', null);
}

/** CURRENT_USER as in prod — a proxy over the Container binding; tests change id/sid via setters */
Container::bind('current_user', CurrentUser::forceCreate());

if (!defined('CURRENT_USER')) {
    define('CURRENT_USER', new CurrentUserProxy());
}

Container::bind('cache', CacheService::forceCreate());

if (!defined('CACHE')) {
    define('CACHE', new CacheProxy());
}

/** DB as in prod — a proxy over the Container binding; tests that need it bind their own 'db' */
if (!defined('DB')) {
    define('DB', new DatabaseProxy());
}
