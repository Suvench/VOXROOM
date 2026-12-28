<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Support/View.php';
ManagerView::layout($db, $pageTitle ?? 'Manager dashboard', $body);
