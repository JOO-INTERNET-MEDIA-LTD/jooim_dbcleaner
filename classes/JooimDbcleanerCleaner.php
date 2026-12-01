<?php
/**
 * JooIM DB Cleaner cleaning service.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__).'/JooimDbcleanerTools.php';
require_once dirname(__FILE__).'/JooimDbcleanerStatistics.php';

class JooimDbcleanerCleaner
{
    protected $db;
    protected $module;
    protected $startedAt = 0.0;
    protected $maxRuntimeSeconds = 120;
    protected $mysqlLockName = '';
    protected $mysqlLockAcquired = false;
    protected $statistics;
    private $stage;

    public function __construct(Module $module)
    {
        $this->db = Db::getInstance();
        $this->module = $module;
        $this->mysqlLockName = 'jooim_dbcleaner_'.sha1(_DB_NAME_._DB_PREFIX_);
    }

    public function run($runType = 'cron')
    {
        $this->startedAt = microtime(true);
        $this->statistics = null;
        $this->stage = 'cleanup_lock';
        $this->maxRuntimeSeconds = max(15, (int) Configuration::get('JOOIM_DBCLEANER_MAX_RUNTIME'));

        $result = array(
            'status' => 'success',
            'message' => '',
            'deleted_guests' => 0,
            'deleted_connections' => 0,
            'deleted_connections_source' => 0,
            'deleted_connections_page' => 0,
            'deleted_orphan_connections_source' => 0,
            'deleted_orphan_connections_page' => 0,
            'layered_filter_cleared' => 0,
            'database_size_mb_before' => $this->databaseSizeMb(),
            'database_size_mb_after' => null,
            'runtime_seconds' => 0,
        );

        if (!Configuration::get('JOOIM_DBCLEANER_ENABLE')) {
            $result['status'] = 'skipped';
            $result['message'] = 'Cleanup is disabled.';
            $this->finishLog($runType, $result);
            return $result;
        }

        try {
            if (!$this->acquireLock()) {
                $result['status'] = 'skipped';
                $result['message'] = 'Another cleanup process is already running.';
                $this->finishLog($runType, $result);
                return $result;
            }
            $this->stage = 'module_schema';
            if (method_exists($this->module, 'ensureDatabaseSchema') && !$this->module->ensureDatabaseSchema()) {
                throw JooimDbcleanerDatabaseFailure::capture($this->db);
            }
            $this->maxRuntimeSeconds = max(15, (int) Configuration::get('JOOIM_DBCLEANER_MAX_RUNTIME'));
            $connectionsRetention = max(1, (int) Configuration::get('JOOIM_DBCLEANER_RETENTION_DAYS'));
            $sourceRetention = max(1, (int) Configuration::get('JOOIM_DBCLEANER_SOURCE_RETENTION_DAYS'));
            $batchSize = max(100, min(100000, (int) Configuration::get('JOOIM_DBCLEANER_BATCH_SIZE')));
            $maxBatches = max(1, min(1000, (int) Configuration::get('JOOIM_DBCLEANER_MAX_BATCHES')));

            if ((int) Configuration::get('JOOIM_DBCLEANER_AGGREGATE_STATS') === 1) {
                $this->stage = 'statistics_preflight';
                $this->statistics = new JooimDbcleanerStatistics($this->db);
            }

            $this->stage = 'source_retention';
            $this->deleteOldConnectionSources($sourceRetention, $batchSize, $maxBatches, $result['deleted_connections_source']);

            if (!$this->runtimeExceeded()) {
                $this->stage = 'connection_retention';
                $this->deleteOldConnectionStats($connectionsRetention, $batchSize, $maxBatches, $result);
            }

            if (Configuration::get('JOOIM_DBCLEANER_CLEAN_ORPHANS') && !$this->runtimeExceeded()) {
                $this->stage = 'orphan_sources';
                $this->deleteOrphanConnectionSources($batchSize, $maxBatches, $result['deleted_orphan_connections_source'], $result['deleted_connections_source']);
            }

            if (Configuration::get('JOOIM_DBCLEANER_CLEAN_ORPHANS') && !$this->runtimeExceeded()) {
                $this->stage = 'orphan_pages';
                $this->deleteOrphanConnectionPages($batchSize, $maxBatches, $result['deleted_orphan_connections_page'], $result['deleted_connections_page']);
            }

            $this->stage = 'layered_filter_cache';
            if (Configuration::get('JOOIM_DBCLEANER_CLEAR_LAYERED_FILTER')
                && JooimDbcleanerTools::tableExists('layered_filter_block')
                && !$this->runtimeExceeded()
            ) {
                $this->execute('TRUNCATE TABLE `'._DB_PREFIX_.'layered_filter_block`');
                $result['layered_filter_cleared'] = 1;
            }

            $this->stage = 'report_retention';
            $this->purgeOldModuleData();

            if ($this->runtimeExceeded()) {
                $result['status'] = 'partial';
                $result['message'] = 'The configured maximum runtime was reached. Remaining rows will be processed by the next cron run.';
            } elseif ($result['message'] === '') {
                $result['message'] = 'Cleanup completed.';
            }
        } catch (Throwable $e) {
            $this->recordFailure($result, $this->stage, $e);
        } finally {
            try {
                $this->releaseLock();
            } catch (Throwable $e) {
                if ($result['status'] !== 'error') {
                    $this->recordFailure($result, 'cleanup_unlock', $e);
                }
            }
        }

        $this->finishLog($runType, $result);
        return $result;
    }

    private function recordFailure(array &$result, $stage, Throwable $error)
    {
        $number = 0;
        if ($error instanceof JooimDbcleanerDatabaseFailure) {
            $number = $error->getCode();
        } elseif ($error instanceof Exception) {
            $number = JooimDbcleanerDatabaseFailure::capture($this->db, $error)->getCode();
        }

        $result['status'] = 'error';
        $result['error_stage'] = $stage;
        $result['mysql_errno'] = $number ?: null;
        $result['message'] = 'Cleanup failed at '.$stage.($number ? ' (MySQL error '.$number.')' : '').'.';
    }

    protected function finishLog($runType, array &$result)
    {
        $result['database_size_mb_after'] = $this->databaseSizeMb();
        $result['runtime_seconds'] = round(microtime(true) - $this->startedAt, 3);
        try {
            $this->insertLog($runType, $result);
        } catch (Throwable $e) {
            if ($result['status'] !== 'error') {
                $this->recordFailure($result, 'cleanup_log', $e);
            }
        }
        Configuration::updateValue('JOOIM_DBCLEANER_LAST_RUN', date('Y-m-d H:i:s'));
        Configuration::updateValue('JOOIM_DBCLEANER_LAST_STATUS', $result['status']);
        Configuration::updateValue('JOOIM_DBCLEANER_LAST_MESSAGE', Tools::substr($result['message'], 0, 255));
    }

    private function databaseSizeMb()
    {
        try {
            return JooimDbcleanerTools::getDatabaseSizeMb();
        } catch (Throwable $ignored) {
            // Size reporting is optional. It must not hide the cleanup result.
            return null;
        }
    }

    protected function runtimeExceeded()
    {
        return (microtime(true) - $this->startedAt) >= $this->maxRuntimeSeconds;
    }

    protected function acquireLock()
    {
        // Fail closed when named locks are unavailable; a configuration flag is not atomic.
        $rows = $this->db->executeS('SELECT GET_LOCK("'.pSQL($this->mysqlLockName).'", 0) AS acquired_lock', true, false);
        if (!is_array($rows) || !isset($rows[0]['acquired_lock'])) {
            throw new RuntimeException('An atomic MySQL cleanup lock is unavailable. Cleanup was not started.');
        }
        $this->mysqlLockAcquired = (int) $rows[0]['acquired_lock'] === 1;
        return $this->mysqlLockAcquired;
    }

    protected function releaseLock()
    {
        if ($this->mysqlLockAcquired) {
            $rows = $this->db->executeS('SELECT RELEASE_LOCK("'.pSQL($this->mysqlLockName).'") AS released_lock', true, false);
            $this->mysqlLockAcquired = false;
            if (!isset($rows[0]['released_lock']) || (int) $rows[0]['released_lock'] !== 1) {
                throw new RuntimeException('Unable to release the cleanup lock.');
            }
        }
    }

    protected function deleteOldConnectionSources($retentionDays, $batchSize, $maxBatches, &$deleted)
    {
        if (!JooimDbcleanerTools::tableExists('connections_source')
            || !JooimDbcleanerTools::columnExists('connections_source', 'date_add')
        ) {
            return;
        }
        for ($batch = 0; $batch < $maxBatches && !$this->runtimeExceeded(); $batch++) {
            $this->stage = 'source_retention';
            if ($this->statistics) {
                $affected = $this->deleteOldSourcesWithStatistics($retentionDays, $batchSize);
                $deleted += $affected;
                if ($affected < $batchSize) {
                    break;
                }
                continue;
            }

            // The core table has an index on date_add. A bounded DELETE ordered by
            // that column avoids scanning or materialising a huge ID list.
            $sql = 'DELETE FROM `'._DB_PREFIX_.'connections_source`
                    WHERE `date_add` < DATE_SUB(NOW(), INTERVAL '.(int) $retentionDays.' DAY)
                    ORDER BY `date_add` ASC
                    LIMIT '.(int) $batchSize;
            $this->execute($sql);

            $affected = (int) $this->db->Affected_Rows();
            $deleted += $affected;
            if ($affected < $batchSize) {
                break;
            }
        }
    }

    protected function deleteOldSourcesWithStatistics($retentionDays, $batchSize)
    {
        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts && !$this->runtimeExceeded(); ++$attempt) {
            $deleted = 0;
            try {
                $committed = $this->statistics->transactional(function () use ($retentionDays, $batchSize, &$deleted) {
                    $this->stage = 'source_retention';
                    $ids = $this->statistics->lockExpiredSourceIds($retentionDays, $batchSize);
                    if (!$ids || $this->runtimeExceeded()) {
                        return false;
                    }
                    $this->stage = 'source_archive';
                    $this->statistics->preserveSources($ids);
                    if ($this->runtimeExceeded()) {
                        return false;
                    }
                    $this->stage = 'source_delete';
                    $this->executeDeleteByIds('connections_source', 'id_connections_source', $ids);
                    $deleted = (int) $this->db->Affected_Rows();
                    return true;
                });
                return $committed ? $deleted : 0;
            } catch (JooimDbcleanerRolledBackConflict $conflict) {
                if ($attempt === $maxAttempts) {
                    throw $conflict;
                }
                // Select and archive again in a fresh transaction, after rollback.
            }
        }

        return 0;
    }

    protected function getOldConnectionIds($retentionDays, $batchSize)
    {
        if (!JooimDbcleanerTools::tableExists('connections')) {
            return array();
        }

        $rows = $this->db->executeS(
            'SELECT `id_connections`
             FROM `'._DB_PREFIX_.'connections`
             WHERE `date_add` < DATE_SUB(NOW(), INTERVAL '.(int) $retentionDays.' DAY)
             ORDER BY `date_add` ASC, `id_connections` ASC
             LIMIT '.(int) $batchSize, true, false
        );

        return $this->extractIds($rows, 'id_connections');
    }

    protected function deleteOldConnectionStats($retentionDays, $batchSize, $maxBatches, array &$result)
    {
        for ($batch = 0; $batch < $maxBatches && !$this->runtimeExceeded(); $batch++) {
            $this->stage = 'connection_retention';
            $ids = $this->getOldConnectionIds($retentionDays, $batchSize);
            if (!$ids) {
                break;
            }

            $guestRows = $this->db->executeS('SELECT DISTINCT `id_guest` FROM `'._DB_PREFIX_.'connections`
                WHERE `id_connections` IN ('.implode(',', array_map('intval', $ids)).')', true, false);
            $guestIds = $this->extractIds($guestRows, 'id_guest');

            $batchTotals = array('deleted_connections_page' => 0, 'deleted_connections_source' => 0, 'deleted_connections' => 0);
            $delete = function () use ($ids, $batchSize, &$batchTotals) {
                if ($this->statistics) {
                    $this->stage = 'connection_archive';
                    $this->statistics->archiveConnections($ids);
                    if ($this->runtimeExceeded()) {
                        return false;
                    }
                }
                $this->stage = 'connection_delete';
                if (JooimDbcleanerTools::tableExists('connections_page')) {
                    $this->deleteChildren('connections_page', $ids, $batchSize, $batchTotals['deleted_connections_page']);
                }
                if (JooimDbcleanerTools::tableExists('connections_source')) {
                    $this->deleteChildren('connections_source', $ids, $batchSize, $batchTotals['deleted_connections_source']);
                }
                if ($this->runtimeExceeded()) {
                    return false;
                }
                $this->executeDeleteByIds('connections', 'id_connections', $ids);
                $batchTotals['deleted_connections'] = (int) $this->db->Affected_Rows();
                if ($this->statistics && $batchTotals['deleted_connections'] !== count($ids)) {
                    throw new RuntimeException('Connection rows changed during aggregation.');
                }
                return true;
            };

            $committed = false;
            try {
                $committed = $this->statistics ? $this->statistics->transactional($delete) : $delete();
            } finally {
                if ($committed || !$this->statistics) {
                    foreach ($batchTotals as $key => $count) {
                        $result[$key] += $count;
                    }
                }
            }
            if (!$committed) {
                break;
            }
            if (!$this->runtimeExceeded()) {
                $this->stage = 'orphan_guests';
                $result['deleted_guests'] += $this->deleteOldGuests($guestIds, $batchSize);
            }
        }
    }

    protected function deleteOrphanConnectionSources($batchSize, $maxBatches, &$deleted, &$total)
    {
        if (!JooimDbcleanerTools::tableExists('connections_source')
            || !JooimDbcleanerTools::tableExists('connections')
        ) {
            return;
        }

        for ($batch = 0; $batch < $maxBatches && !$this->runtimeExceeded(); $batch++) {
            $rows = $this->db->executeS(
                'SELECT cs.`id_connections_source`
                 FROM `'._DB_PREFIX_.'connections_source` cs
                 LEFT JOIN `'._DB_PREFIX_.'connections` c
                   ON c.`id_connections` = cs.`id_connections`
                 WHERE c.`id_connections` IS NULL
                 ORDER BY cs.`id_connections_source` ASC
                 LIMIT '.(int) $batchSize, true, false
            );
            $ids = $this->extractIds($rows, 'id_connections_source');
            if (!$ids) {
                break;
            }

            $this->executeDeleteByIds('connections_source', 'id_connections_source', $ids);
            $affected = (int) $this->db->Affected_Rows();
            $deleted += $affected;
            $total += $affected;
        }
    }

    protected function deleteOrphanConnectionPages($batchSize, $maxBatches, &$deleted, &$total)
    {
        if (!JooimDbcleanerTools::tableExists('connections_page') || !JooimDbcleanerTools::tableExists('connections')) {
            return;
        }
        for ($batch = 0; $batch < $maxBatches && !$this->runtimeExceeded(); $batch++) {
            $sql = 'DELETE FROM `'._DB_PREFIX_.'connections_page`
                WHERE NOT EXISTS (SELECT 1 FROM `'._DB_PREFIX_.'connections` c
                    WHERE c.`id_connections` = `'._DB_PREFIX_.'connections_page`.`id_connections`)
                LIMIT '.(int) $batchSize;
            $this->execute($sql);
            $affected = (int) $this->db->Affected_Rows();
            $deleted += $affected;
            $total += $affected;
            if ($affected < $batchSize) {
                break;
            }
        }
    }

    protected function deleteOldGuests(array $ids, $batchSize)
    {
        // guest has no date_add: only IDs from expired connections are eligible.
        // Preserve every customer, cart and remaining connection, across all shops.
        if (!$ids || !JooimDbcleanerTools::tableExists('guest')
            || !JooimDbcleanerTools::tableExists('cart')) {
            return 0;
        }
        $sql = 'DELETE FROM `'._DB_PREFIX_.'guest`
            WHERE `id_guest` IN ('.implode(',', array_map('intval', $ids)).')
              AND COALESCE(`id_customer`, 0) = 0
              AND NOT EXISTS (SELECT 1 FROM `'._DB_PREFIX_.'cart` cart
                  WHERE cart.`id_guest` = `'._DB_PREFIX_.'guest`.`id_guest`)
              AND NOT EXISTS (SELECT 1 FROM `'._DB_PREFIX_.'connections` c
                  WHERE c.`id_guest` = `'._DB_PREFIX_.'guest`.`id_guest`)
            LIMIT '.(int) $batchSize;
        $this->execute($sql);
        return (int) $this->db->Affected_Rows();
    }

    protected function extractIds($rows, $column)
    {
        if (!is_array($rows)) {
            throw JooimDbcleanerDatabaseFailure::capture($this->db);
        }
        $ids = array();
        foreach ($rows as $row) {
            if (isset($row[$column])) {
                $id = (int) $row[$column];
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    protected function deleteChildren($table, array $ids, $batchSize, &$deleted)
    {
        while (!$this->runtimeExceeded()) {
            $sql = 'DELETE FROM `'._DB_PREFIX_.pSQL($table).'`
                WHERE `id_connections` IN ('.implode(',', array_map('intval', $ids)).')
                LIMIT '.(int) $batchSize;
            $this->execute($sql);
            $affected = (int) $this->db->Affected_Rows();
            $deleted += $affected;
            if ($affected < $batchSize) {
                break;
            }
        }
    }

    protected function executeDeleteByIds($table, $column, array $ids)
    {
        if (!$ids) {
            return true;
        }

        $idsSql = implode(',', array_map('intval', $ids));
        $sql = 'DELETE FROM `'._DB_PREFIX_.pSQL($table).'`
                WHERE `'.pSQL($column).'` IN ('.$idsSql.')';
        $this->execute($sql);
        return true;
    }

    protected function purgeOldModuleData()
    {
        $days = JooimDbcleanerTools::statisticsRetentionDays();
        $batchSize = max(100, min(100000, (int) Configuration::get('JOOIM_DBCLEANER_BATCH_SIZE')));
        $tables = array(
            'jooim_dbcleaner_log' => '`date_add` < DATE_SUB(NOW(), INTERVAL 365 DAY)',
            'jooim_dbcleaner_traffic_daily' => '`date_day` < DATE_SUB(CURDATE(), INTERVAL '.$days.' DAY)',
            'jooim_dbcleaner_order_source_daily' => '`date_day` < DATE_SUB(CURDATE(), INTERVAL '.$days.' DAY)',
            'jooim_dbcleaner_order_attribution' => '`date_add` < DATE_SUB(NOW(), INTERVAL '.$days.' DAY)',
            'jooim_dbcleaner_pending_source' => '`date_day` < DATE_SUB(CURDATE(), INTERVAL '.$days.' DAY)',
        );
        foreach ($tables as $table => $where) {
            if ($this->runtimeExceeded()) {
                break;
            }
            if (JooimDbcleanerTools::tableExists($table)) {
                $this->execute('DELETE FROM `'._DB_PREFIX_.$table.'` WHERE '.$where.' LIMIT '.$batchSize);
            }
        }
    }

    private function execute($sql)
    {
        try {
            $success = $this->db->execute($sql);
        } catch (Exception $error) {
            throw JooimDbcleanerDatabaseFailure::capture($this->db, $error);
        }
        if (!$success) {
            throw JooimDbcleanerDatabaseFailure::capture($this->db);
        }
    }

    protected function insertLog($runType, array $result)
    {
        if (!JooimDbcleanerTools::tableExists('jooim_dbcleaner_log')) {
            return;
        }

        if (!$this->db->insert('jooim_dbcleaner_log', array(
            'id_shop' => (int) (Context::getContext()->shop ? Context::getContext()->shop->id : 0),
            'date_add' => date('Y-m-d H:i:s'),
            'run_type' => pSQL($runType),
            'status' => pSQL($result['status']),
            'deleted_guests' => (int) $result['deleted_guests'],
            'deleted_connections' => (int) $result['deleted_connections'],
            'deleted_connections_source' => (int) $result['deleted_connections_source'],
            'deleted_connections_page' => (int) $result['deleted_connections_page'],
            'deleted_orphan_connections_source' => (int) $result['deleted_orphan_connections_source'],
            'deleted_orphan_connections_page' => (int) $result['deleted_orphan_connections_page'],
            'layered_filter_cleared' => (int) $result['layered_filter_cleared'],
            'database_size_mb_before' => $result['database_size_mb_before'] === null ? null : (float) $result['database_size_mb_before'],
            'database_size_mb_after' => $result['database_size_mb_after'] === null ? null : (float) $result['database_size_mb_after'],
            'runtime_seconds' => (float) $result['runtime_seconds'],
            'message' => pSQL($result['message'], true),
        ))) {
            throw new RuntimeException('Unable to save the cleanup log.');
        }
    }
}
