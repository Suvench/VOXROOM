<?php

declare(strict_types=1);

$managerPermission = 'manager.audit.view';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Support/AuditLogFilters.php';
require_once __DIR__ . '/../../src/Models/AuditLogRepository.php';

$filters = AuditLogFilters::fromQuery($_GET);
$repository = new AuditLogRepository($db);
$result = $repository->search($filters);
$entities = $repository->entities();
$pageUrl = static function (int $page) use ($filters): string {
    return 'audit.php?' . http_build_query([
        'user' => $filters['user'],
        'action' => $filters['action'],
        'entity' => $filters['entity'],
        'from' => $filters['from_value'],
        'to' => $filters['to_value'],
        'q' => $filters['search'],
        'page' => $page,
    ]);
};

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Accountability</p><h1>Audit history</h1></div></div>
<?php if ($filters['errors']): ?>
    <div class="manager-alert error" role="alert">
        <ul><?php foreach ($filters['errors'] as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>
<form class="manager-filters-wide audit-log-filters" method="get">
    <div class="field"><label for="filter_user">User</label><input id="filter_user" name="user" value="<?= View::e($filters['user']) ?>" placeholder="Name or email; System for system events"></div>
    <div class="field"><label for="filter_action">Action</label><input id="filter_action" name="action" value="<?= View::e($filters['action']) ?>" placeholder="e.g. payment_refunded"></div>
    <div class="field"><label for="filter_entity">Affected module</label><select id="filter_entity" name="entity"><option value="">All modules</option><?php foreach ($entities as $entity): ?><option value="<?= View::e($entity) ?>" <?= $filters['entity'] === $entity ? 'selected' : '' ?>><?= View::e(ucwords(str_replace('_', ' ', $entity))) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="filter_from">From</label><input id="filter_from" type="date" name="from" value="<?= View::e($filters['from_value']) ?>"></div>
    <div class="field"><label for="filter_to">To</label><input id="filter_to" type="date" name="to" value="<?= View::e($filters['to_value']) ?>"></div>
    <div class="field"><label for="filter_search">Search details</label><input id="filter_search" name="q" value="<?= View::e($filters['search']) ?>" placeholder="Action, record ID, or details"></div>
    <button class="secondary-button" type="submit">Filter logs</button>
    <a class="text-link" href="audit.php">Clear filters</a>
</form>

<section class="manager-panel">
    <h2><?= number_format((int) $result['total']) ?> audit records</h2>
    <div class="manager-table-wrap">
        <table class="manager-table">
            <thead><tr><th>When</th><th>User</th><th>Action</th><th>Affected module</th><th>Record ID</th><th>Details</th></tr></thead>
            <tbody>
                <?php foreach ($result['entries'] as $entry): ?>
                    <tr>
                        <td><?= View::e((new DateTimeImmutable($entry['created_at']))->format('M j, Y g:i:s A')) ?></td>
                        <td><?= View::e($entry['user_name'] ?: 'System / unavailable') ?><br><span><?= View::e($entry['user_email'] ?: '') ?></span></td>
                        <td><?= View::e($entry['action']) ?></td>
                        <td><?= View::e(ucwords(str_replace('_', ' ', $entry['entity']))) ?></td>
                        <td><?= View::e($entry['entity_id'] ?? '—') ?></td>
                        <td class="audit-details"><?= View::e($entry['details'] ?: '') ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$result['entries']): ?><tr><td colspan="6" class="table-empty">No audit records match these filters.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="result-note">Page <?= (int) $result['page'] ?> of <?= (int) $result['total_pages'] ?> · <?= (int) $result['page_size'] ?> records per page</p>
    <?php if ($result['total_pages'] > 1): ?>
        <nav class="history-pagination" aria-label="Audit log pages">
            <?php if ($result['page'] > 1): ?><a class="secondary-button" href="<?= View::e($pageUrl($result['page'] - 1)) ?>">Previous</a><?php endif; ?>
            <span>Page <?= (int) $result['page'] ?> of <?= (int) $result['total_pages'] ?></span>
            <?php if ($result['page'] < $result['total_pages']): ?><a class="secondary-button" href="<?= View::e($pageUrl($result['page'] + 1)) ?>">Next</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?php
$pageTitle = 'Audit history';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
