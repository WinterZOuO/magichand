<?php
/**
 * MagicBusiness admin status page (Phase 0): plugin/MagicBusiness/
 * Administrator only (checked server-side). Uses AVideo's standard Page layout.
 * Shows plugin/schema status and offers a CSRF-protected "run pending migrations" action.
 */
global $global, $config;
if (!isset($global['systemRootPath'])) {
    require_once '../../videos/configuration.php';
}
if (!User::isAdmin()) {
    forbiddenPage('Administrator access required');
    exit;
}
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';

$plugin = AVideoPlugin::loadPluginIfEnabled('MagicBusiness');

use MagicBusiness\Services\Csrf;
use MagicBusiness\Services\StatusService;

$_page = new Page(['MagicBusiness']);
$e = static function ($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};

if (!$plugin) {
    ?>
    <div class="container-fluid" style="padding-top:20px">
        <div class="alert alert-warning">
            <strong>MagicBusiness is not enabled.</strong>
            Enable it in <a href="<?php echo $e($global['webSiteRootURL']); ?>plugins">Plugins</a>, then reload this page.
        </div>
    </div>
    <?php
    $_page->print();
    exit;
}

$data = StatusService::collect(true);
$csrf = Csrf::issue((int) User::getId(), session_id(), Csrf::keyFor((string) ($global['saltV2'] ?? $global['salt'] ?? '')));
$pending = $data['database']['pending'] ?? [];
?>
<div class="container-fluid" style="padding-top:20px">
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title"><i class="fas fa-magic"></i> MagicBusiness
                <small>v<?php echo $e($data['version']); ?> &middot; phase <?php echo $e($data['phase']); ?></small>
            </h3>
        </div>
        <div class="panel-body">
            <p>
                Overall status:
                <?php if (!empty($data['ok'])) { ?>
                    <span class="label label-success" id="mb-status">OK</span>
                <?php } else { ?>
                    <span class="label label-warning" id="mb-status">ATTENTION</span>
                <?php } ?>
            </p>

            <h4>Database (<code>mh_</code> tables only)</h4>
            <?php if (isset($data['database']['error'])) { ?>
                <div class="alert alert-danger">Database check failed: <?php echo $e($data['database']['error']); ?></div>
            <?php } else { ?>
                <table class="table table-condensed table-striped" id="mb-migrations">
                    <thead><tr><th>Version</th><th>Name</th><th>Applied (UTC)</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['database']['applied'] as $row) { ?>
                        <tr><td><?php echo $e(sprintf('%04d', $row['version'])); ?></td><td><?php echo $e($row['name']); ?></td><td><?php echo $e($row['appliedAtUtc']); ?></td></tr>
                    <?php } ?>
                    <?php foreach ($pending as $v) { ?>
                        <tr class="warning"><td><?php echo $e(sprintf('%04d', $v)); ?></td><td colspan="2">pending</td></tr>
                    <?php } ?>
                    </tbody>
                </table>
                <?php if (!$data['database']['migrationsTable'] || $pending) { ?>
                    <button class="btn btn-primary" id="mb-run-migrations"><i class="fas fa-database"></i> Run pending migrations</button>
                    <span id="mb-migrate-result" style="margin-left:10px"></span>
                <?php } else { ?>
                    <span class="text-success"><i class="fas fa-check"></i> Schema is up to date.</span>
                <?php } ?>
            <?php } ?>

            <h4 style="margin-top:25px">Platform</h4>
            <ul class="list-unstyled">
                <li>AVideo release: <code><?php echo $e($data['avideo']['release'] ?? 'unknown'); ?></code> (commit <code><?php echo $e(substr((string) ($data['avideo']['commit'] ?? ''), 0, 12)); ?></code>)</li>
                <li>AVideo DB schema version: <code><?php echo $e($data['avideo']['dbSchemaVersion'] ?? 'unknown'); ?></code></li>
                <li>PHP: <code><?php echo $e($data['avideo']['php'] ?? ''); ?></code></li>
                <li>Log level: <code><?php echo $e($data['config']['logLevel'] ?? ''); ?></code>
                    &middot; playback probe: <code><?php echo $e($data['config']['playbackProbeMode'] ?? ''); ?></code></li>
            </ul>
            <p class="text-muted">
                API: <code>plugin/API/get.json.php?APIPlugin=MagicBusiness&amp;APIName=status</code>
            </p>
        </div>
    </div>
</div>
<script>
$(function () {
    $('#mb-run-migrations').on('click', function () {
        var $btn = $(this).prop('disabled', true);
        $.ajax({
            url: webSiteRootURL + 'plugin/MagicBusiness/Controllers/migrate.json.php',
            method: 'POST',
            data: {csrf: <?php echo json_encode($csrf); ?>},
            dataType: 'json'
        }).done(function (r) {
            $('#mb-migrate-result').text('Applied: ' + (r.applied.length ? r.applied.join(', ') : 'nothing'));
            setTimeout(function () { location.reload(); }, 800);
        }).fail(function (xhr) {
            var m = (xhr.responseJSON && xhr.responseJSON.msg) || xhr.statusText;
            $('#mb-migrate-result').addClass('text-danger').text('Failed: ' + m);
            $btn.prop('disabled', false);
        });
    });
});
</script>
<?php
$_page->print();
