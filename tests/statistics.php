<?php
require __DIR__.'/run.php';

function statisticsFixture()
{
    $db = fixture();
    $ddl = array(
        'ALTER TABLE custom_connections ADD COLUMN id_shop INTEGER DEFAULT 1',
        'ALTER TABLE custom_connections ADD COLUMN http_referer TEXT',
        'ALTER TABLE custom_connections_source ADD COLUMN http_referer TEXT',
        'ALTER TABLE custom_connections_source ADD COLUMN request_uri TEXT',
        'ALTER TABLE custom_cart ADD COLUMN id_shop INTEGER DEFAULT 1',
        'CREATE TABLE custom_orders (id_order INTEGER PRIMARY KEY, id_shop INTEGER, id_cart INTEGER, date_add TEXT, id_address_delivery INTEGER)',
        'CREATE TABLE custom_address (id_address INTEGER PRIMARY KEY, id_country INTEGER)',
        'CREATE TABLE custom_country (id_country INTEGER PRIMARY KEY, iso_code TEXT)',
        'CREATE TABLE custom_country_lang (id_country INTEGER, id_lang INTEGER, name TEXT)',
        'CREATE TABLE custom_jooim_dbcleaner_pending_source (id_connections INTEGER PRIMARY KEY, date_day TEXT, source_type TEXT,
            source_domain TEXT, utm_source TEXT, utm_medium TEXT, utm_campaign TEXT)',
        'CREATE TABLE custom_jooim_dbcleaner_traffic_daily (id_shop INTEGER, date_day TEXT, source_type TEXT, source_domain TEXT,
            utm_source TEXT, utm_medium TEXT, utm_campaign TEXT, visits INTEGER, pageviews INTEGER, orders INTEGER,
            UNIQUE(id_shop,date_day,source_type,source_domain,utm_source,utm_medium,utm_campaign))',
        'CREATE TABLE custom_jooim_dbcleaner_order_source_daily (id_shop INTEGER, date_day TEXT, country_iso TEXT, country_name TEXT,
            source_type TEXT, source_domain TEXT, orders INTEGER, UNIQUE(id_shop,date_day,country_iso,source_type,source_domain))',
        'CREATE TABLE custom_jooim_dbcleaner_order_attribution (id_order INTEGER PRIMARY KEY, id_shop INTEGER, date_add TEXT,
            country_iso TEXT, country_name TEXT, source_type TEXT, source_domain TEXT)',
    );
    foreach ($ddl as $sql) {
        $db->pdo->exec($sql);
    }
    Configuration::$values[Jooim_dbcleaner::CONFIG_AGGREGATE] = 1;
    Configuration::$values[Jooim_dbcleaner::CONFIG_STATS_RETENTION] = 90;
    Configuration::$values['PS_LANG_DEFAULT'] = 1;
    return $db;
}

$db = statisticsFixture();
$db->pdo->exec("INSERT INTO custom_connections VALUES
    (1,10,datetime('now','-10 days'),1,NULL),
    (2,10,datetime('now','-11 days'),2,'https://other-shop.example/'),
    (3,10,datetime('now','-12 days'),1,'https://earlier.example/'),
    (4,40,datetime('now','-100 days'),1,NULL),
    (5,50,datetime('now','-1 days'),1,NULL),
    (6,10,datetime('now','-10 days'),1,'https://tie-winner.example/')");
$db->pdo->exec("INSERT INTO custom_connections_source VALUES
    (1,1,datetime('now','-10 days'),'https://www.google.com/a?private=example','/product?utm_medium=cpc&utm_campaign=launch&gclid=secret'),
    (2,1,datetime('now','-9 days'),'https://later.example/','/'),
    (3,99,datetime('now','-10 days'),'https://orphan.example/','/'),
    (4,5,datetime('now','-1 days'),'https://recent.example/','/')");
$db->pdo->exec("INSERT INTO custom_connections_page VALUES
    (1,1,datetime('now','-10 days')),(1,2,datetime('now','-10 days'))");
$db->pdo->exec("INSERT INTO custom_cart VALUES (10,10,1), (11,10,2)");
$db->pdo->exec("INSERT INTO custom_orders VALUES
    (1,1,10,datetime('now','-8 days'),1),(2,2,11,datetime('now','-8 days'),1)");
$db->pdo->exec("INSERT INTO custom_address VALUES (1,1)");
$db->pdo->exec("INSERT INTO custom_country VALUES (1,'SK')");
$db->pdo->exec("INSERT INTO custom_country_lang VALUES (1,1,'Slovakia')");
$db->pdo->exec("INSERT INTO custom_jooim_dbcleaner_traffic_daily VALUES
    (1,date('now','-91 days'),'direct','','','','',8,8,0),
    (1,date('now','-60 days'),'direct','','','','',4,4,0)");
$cleaner = new CleanerProbe(new TestModule);
$result = $cleaner->run('cron');
check($result['status'] === 'success' && $result['deleted_connections_source'] === 3, 'shorter raw source retention still applied');
$pending = $db->pdo->query('SELECT * FROM custom_jooim_dbcleaner_pending_source')->fetchAll(PDO::FETCH_ASSOC);
check(count($pending) === 1 && $pending[0]['source_domain'] === 'google.com' && $pending[0]['utm_campaign'] === 'launch', 'only one compact source survives separate retention');
check((int) $db->pdo->query("SELECT COUNT(*) FROM custom_jooim_dbcleaner_traffic_daily WHERE visits=8")->fetchColumn() === 0
    && (int) $db->pdo->query("SELECT COUNT(*) FROM custom_jooim_dbcleaner_traffic_daily WHERE visits=4")->fetchColumn() === 1, 'configured summary retention applied');

Configuration::$values[Jooim_dbcleaner::CONFIG_RETENTION] = 7;
$result = $cleaner->run('manual');
check($result['status'] === 'success' && $result['deleted_connections'] === 4, 'manual cleanup uses saved retention rules');
$google = $db->pdo->query("SELECT * FROM custom_jooim_dbcleaner_traffic_daily WHERE source_domain='google.com'")->fetch(PDO::FETCH_ASSOC);
check($google && (int) $google['visits'] === 1 && (int) $google['pageviews'] === 2 && $google['source_type'] === 'paid_search'
    && $google['utm_campaign'] === 'launch', 'expired visit counted once with all pageviews and archived source');
check((int) $db->pdo->query("SELECT COALESCE(SUM(visits),0) FROM custom_jooim_dbcleaner_traffic_daily WHERE visits<>4")->fetchColumn() === 4, 'old out-of-retention and recent connections not counted');
$orders = $db->pdo->query('SELECT id_shop, source_domain, orders FROM custom_jooim_dbcleaner_order_source_daily ORDER BY id_shop')->fetchAll(PDO::FETCH_ASSOC);
check(count($orders) === 2 && $orders[0]['source_domain'] === 'tie-winner.example' && $orders[1]['source_domain'] === 'other-shop.example'
    && (int) $orders[0]['orders'] === 1 && (int) $orders[1]['orders'] === 1, 'orders link to the last preceding connection in their own shop');
check((int) $db->pdo->query('SELECT COUNT(*) FROM custom_jooim_dbcleaner_pending_source')->fetchColumn() === 0, 'temporary source summary removed with parent');
$cleaner->run('cron');
check((int) $db->pdo->query('SELECT SUM(orders) FROM custom_jooim_dbcleaner_traffic_daily')->fetchColumn() === 2, 'reruns do not duplicate archived orders');

foreach (array('jooim_dbcleaner_pending_source', 'jooim_dbcleaner_traffic_daily') as $failureTable) {
    $db = statisticsFixture();
    $db->pdo->exec("INSERT INTO custom_connections VALUES (1,10,datetime('now','-40 days'),1,NULL)");
    $db->pdo->exec("INSERT INTO custom_connections_source VALUES (1,1,datetime('now','-10 days'),'https://example.com/','/')");
    $db->pdo->exec("INSERT INTO custom_connections_page VALUES (1,1,datetime('now','-40 days'))");
    $db->failWriteTable = $failureTable;
    $cleaner = new CleanerProbe(new TestModule);
    $result = $cleaner->run();
    check($result['status'] === 'error' && $db->released === 1, 'write failure produces an error and releases lock');
    $expectedStage = $failureTable === 'jooim_dbcleaner_pending_source' ? 'source_archive' : 'connection_archive';
    check($result['error_stage'] === $expectedStage && $result['mysql_errno'] === 1142, 'rollback preserves original failure stage and errno');
    check($db->logs[0]['message'] === 'Cleanup failed at '.$expectedStage.' (MySQL error 1142).', 'log stores only safe diagnostic values');

    check((int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections')->fetchColumn() === 1
        && (int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections_page')->fetchColumn() === 1, 'failed archive preserves its parent and page rows');
    if ($failureTable === 'jooim_dbcleaner_pending_source') {
        check((int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections_source')->fetchColumn() === 1, 'failed source preservation leaves raw source');
    }
    $db->failWriteTable = '';
    check($cleaner->run()['status'] === 'success'
        && (int) $db->pdo->query('SELECT SUM(visits) FROM custom_jooim_dbcleaner_traffic_daily')->fetchColumn() === 1, 'retry archives exactly once');
}

$db = statisticsFixture();
$db->pdo->exec("INSERT INTO custom_connections VALUES (1,10,datetime('now','-40 days'),1,NULL)");
$db->pdo->exec("INSERT INTO custom_connections_page VALUES (1,1,datetime('now','-40 days'))");
$cleaner = new CleanerProbe(new TestModule);
$db->afterDelete = function ($query) use ($cleaner) {
    if (strpos($query, 'DELETE FROM `custom_connections_page`') === 0) {
        $cleaner->expire();
    }
};
check($cleaner->run()['status'] === 'partial', 'deadline during archiving reports partial');
check((int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections_page')->fetchColumn() === 1
    && (int) $db->pdo->query('SELECT COUNT(*) FROM custom_jooim_dbcleaner_traffic_daily')->fetchColumn() === 0, 'deadline rolls back raw deletion and aggregate together');
$db->afterDelete = null;
$db->transactional = false;
check($cleaner->run()['status'] === 'error'
    && (int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections')->fetchColumn() === 1, 'nontransactional schema safely rejects archival cleanup');
$db = statisticsFixture();
$db->pdo->exec("INSERT INTO custom_connections VALUES (1,10,datetime('now','-40 days'),1,NULL)");
$db->pdo->exec("INSERT INTO custom_connections_source VALUES (1,1,datetime('now','-40 days'),'https://example.com/','/item?utm_campaign=%FF&utm_source=shop')");
$result = (new CleanerProbe(new TestModule))->run();
$row = $db->pdo->query("SELECT visits, utm_campaign, utm_source FROM custom_jooim_dbcleaner_traffic_daily")->fetch(PDO::FETCH_ASSOC);
check($result['status'] === 'success' && (int) $row['visits'] === 1 && $row['utm_campaign'] === '' && $row['utm_source'] === 'shop',
    'invalid UTF-8 campaign bytes are omitted without losing the visit or valid labels');

$db = statisticsFixture();
Configuration::$values[Jooim_dbcleaner::CONFIG_MAX_BATCHES] = 2;
$seed = $db->pdo->prepare("INSERT INTO custom_connections VALUES (?,10,datetime('now','-40 days'),1,NULL)");
for ($i = 1; $i <= 101; ++$i) {
    $seed->execute(array($i));
}
$deletes = 0;
$db->failWriteNumber = 1205;
$db->failOnWrite = function ($sql) use (&$deletes) {
    return strpos($sql, 'DELETE FROM `custom_connections`') === 0 && ++$deletes === 2;
};
$cleaner = new CleanerProbe(new TestModule);
$result = $cleaner->run();
check($result['status'] === 'error' && $result['error_stage'] === 'connection_delete' && $result['mysql_errno'] === 1205
    && $result['deleted_connections'] === 100, 'later error retains completed deletion count and driver code');
check((int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections')->fetchColumn() === 1
    && (int) $db->pdo->query('SELECT SUM(visits) FROM custom_jooim_dbcleaner_traffic_daily')->fetchColumn() === 100,
    'failed second batch does not publish its aggregate');
$db->failOnWrite = null;
check($cleaner->run()['deleted_connections'] === 1
    && (int) $db->pdo->query('SELECT SUM(visits) FROM custom_jooim_dbcleaner_traffic_daily')->fetchColumn() === 101,
    'retry accounts for the remaining visit exactly once');

foreach (array('recovered', 'persistent', 'deadline', 'rollback_failed', 'commit_failed') as $scenario) {
    $db = statisticsFixture();
    $db->pdo->exec("INSERT INTO custom_connections VALUES (1,10,datetime('now','-10 days'),1,NULL)");
    $db->pdo->exec("INSERT INTO custom_connections_source VALUES (1,1,datetime('now','-10 days'),'https://example.com/','/item?utm_campaign=before')");
    $cleaner = new CleanerProbe(new TestModule);
    $db->failWriteNumber = 1020;
    $deletes = 0;
    $db->failOnWrite = function ($sql) use ($scenario, &$deletes) {
        if ($scenario === 'rollback_failed' && $sql === 'ROLLBACK') {
            return true;
        }
        if ($scenario === 'commit_failed') {
            return $sql === 'COMMIT';
        }
        return strpos($sql, 'DELETE FROM `custom_connections_source`') === 0
            && (++$deletes === 1 || $scenario === 'persistent');
    };
    $db->afterDelete = function ($sql) use ($db, $cleaner, $scenario) {
        if ($sql !== 'ROLLBACK') {
            return;
        }
        if ($scenario === 'deadline') {
            $cleaner->expire();
        }
        if ($scenario === 'recovered') {
            check((int) $db->pdo->query('SELECT COUNT(*) FROM custom_jooim_dbcleaner_pending_source')->fetchColumn() === 0,
                'conflicted archive is rolled back before retry');
            $db->pdo->exec("UPDATE custom_connections_source SET request_uri='/item?utm_campaign=after'");
        }
    };
    $result = $cleaner->run('cron');
    $expectedAttempts = array('recovered' => 2, 'persistent' => 3, 'deadline' => 1, 'rollback_failed' => 1, 'commit_failed' => 1);
    check(count(array_keys($db->queries, 'START TRANSACTION', true)) === $expectedAttempts[$scenario]
        && $db->released === 1, 'source retry budget and lock release for '.$scenario);
    $lockingReads = array_filter($db->queries, function ($sql) {
        return strpos($sql, 'SELECT id_connections_source FROM `custom_connections_source`') === 0
            && substr($sql, -11) === ' FOR UPDATE';
    });
    check(count($lockingReads) === $expectedAttempts[$scenario], 'each attempt selects a fresh, locked source batch');
    if ($scenario === 'recovered') {
        check($result['status'] === 'success' && $result['deleted_connections_source'] === 1,
            'transient 1020 recovers and counts the committed delete once');
        check($db->pdo->query('SELECT utm_campaign FROM custom_jooim_dbcleaner_pending_source')->fetchColumn() === 'after',
            'retry archives the fresh source value');
        continue;
    }
    if ($scenario === 'rollback_failed') {
        $db->pdo->exec('ROLLBACK');
    }
    $expectedStatus = $scenario === 'deadline' ? 'partial' : 'error';
    check($result['status'] === $expectedStatus && $result['deleted_connections_source'] === 0
        && (int) $db->pdo->query('SELECT COUNT(*) FROM custom_connections_source')->fetchColumn() === 1
        && (int) $db->pdo->query('SELECT COUNT(*) FROM custom_jooim_dbcleaner_pending_source')->fetchColumn() === 0,
        'incomplete source batch is not counted for '.$scenario);
    if ($expectedStatus === 'error') {
        check($result['error_stage'] === 'source_delete' && $result['mysql_errno'] === 1020,
            'uncleared conflict retains the original diagnostic for '.$scenario);
    }
}

echo "Statistics tests passed for retention, archives, multishop, rollback and bounded source retries.\n";
