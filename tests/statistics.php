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
echo "Statistics tests passed for source retention, archives, multishop, retry and rollback.\n";
