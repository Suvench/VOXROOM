<?php

declare(strict_types=1);

$managerPermission = 'manager.policies.manage';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Models/SystemSettingsRepository.php';

$settingsRepository = new SystemSettingsRepository($db);
$definitions = SystemSettingsRepository::definitions();
$settings = $settingsRepository->all();
$errors = [];
$flash = ManagerAccess::consumeFlash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $submitted = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        [$validated, $errors] = $settingsRepository->validate($submitted);
        if ($errors === []) {
            try {
                $settingsRepository->save($validated, (int) $_SESSION['user']['id']);
                ManagerAccess::setFlash('success', 'System configuration saved.');
                header('Location: policies.php');
                exit;
            } catch (PDOException $exception) {
                error_log('System configuration save failed: ' . $exception->getMessage());
                $errors[] = 'Unable to save system configuration. Please try again.';
            }
        }
    }
}

$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Business configuration</p><h1>System configuration</h1></div></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="manager-panel">
    <h2>Weekly operating hours</h2>
    <form method="post" action="hours.php"><p>Configure each day independently. A close time earlier than opening time means the venue closes the following day.</p><button class="button" type="submit">Manage operating hours</button></form>
</section>
<section class="manager-panel">
    <h2>Booking policies</h2>
    <form method="post" class="manager-form manager-form-grid">
        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
        <?php foreach ($definitions as $key => $definition): ?>
            <?php
            $postedSettings = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
            $postedValue = $postedSettings[$key] ?? null;
            $current = is_string($postedValue) || is_numeric($postedValue) ? (string) $postedValue : $settings[$key];
            $step = $definition['type'] === 'amount' ? '0.01' : '1';
            ?>
            <div class="field"><label for="<?= View::e($key) ?>"><?= View::e($definition['label']) ?></label>
                <input id="<?= View::e($key) ?>" name="settings[<?= View::e($key) ?>]" value="<?= View::e($current) ?>" type="number" min="<?= View::e($definition['minimum']) ?>" max="<?= View::e($definition['maximum']) ?>" step="<?= $step ?>" required>
            </div>
        <?php endforeach; ?>
        <button class="button" type="submit">Save configuration</button>
    </form>
    <p class="muted">A zero cancellation or rescheduling cutoff adds no time restriction beyond existing booking status and future-time checks. Deposit values apply to new reservations; existing booking deposits are unchanged.</p>
</section>
<?php
$pageTitle = 'System configuration';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
