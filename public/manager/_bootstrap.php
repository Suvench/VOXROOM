<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/ManagerAccess.php';
require_once __DIR__ . '/../../src/Support/ManagerView.php';

$db = databaseConnection();
ManagerAccess::requireManager($db, $managerPermission);
