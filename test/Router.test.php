<?php

declare(strict_types=1);

define('TESTING_MODE', true);

require_once __DIR__ . '/TestHelpers.php';
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/router.php';

// Served from the document root
assertEquals('list', routeName('/list', '/index.php'), 'routeName: endpoint without trailing slash');
assertEquals('rename', routeName('/rename/', '/index.php'), 'routeName: endpoint with trailing slash');
assertEquals('list', routeName('/list/?path=a%2Fb', '/index.php'), 'routeName: query string ignored');
assertEquals(null, routeName('/', '/index.php'), 'routeName: root is not an endpoint');
assertEquals(null, routeName('/index.php', '/index.php'), 'routeName: front controller is not an endpoint');
assertEquals(null, routeName('/config.php', '/index.php'), 'routeName: config.php is not an endpoint');
assertEquals('url', routeName('/url', '/index.php'), 'routeName: URL issuing endpoint');
assertEquals(null, routeName('/nope', '/index.php'), 'routeName: unknown name rejected');
assertEquals(null, routeName('/List', '/index.php'), 'routeName: names are case-sensitive');
assertEquals(null, routeName('/list//', '/index.php'), 'routeName: doubled slash rejected');
assertEquals(null, routeName('/list/extra', '/index.php'), 'routeName: extra segment rejected');
assertEquals(null, routeName('/../list', '/index.php'), 'routeName: dot-dot segment rejected');
assertEquals(null, routeName('/data/sample.txt', '/index.php'), 'routeName: storage-like path rejected');

assertEquals(null, routeName('/%6cist', '/index.php'), 'routeName: percent-encoded name rejected');
assertEquals(null, routeName('/list%2f', '/index.php'), 'routeName: encoded slash rejected');
assertEquals(null, routeName("/list\n", '/index.php'), 'routeName: trailing newline rejected');
assertEquals(null, routeName('/list/..%2f', '/index.php'), 'routeName: encoded traversal rejected');

// Served from a subdirectory
assertEquals('move', routeName('/files/move', '/files/index.php'), 'routeName: base path stripped');
assertEquals(null, routeName('/move', '/files/index.php'), 'routeName: request outside base path rejected');
assertEquals(null, routeName('/filesmove', '/files/index.php'), 'routeName: base path must end at a slash');

echo "All Router tests passed.\n";
