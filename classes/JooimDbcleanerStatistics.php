<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Save compact reports from existing PrestaShop data. The cleaner owns the
 * transaction that couples these writes to removal of the corresponding rows.
 */
final class JooimDbcleanerStatistics
{
    private $db;
    private $days;
    private $hasSources;
    private $hasPages;
    private $hasConnections;
    private $hasOrders;

    public function __construct($db)
    {
        $this->db = $db;
        $this->days = JooimDbcleanerTools::statisticsRetentionDays();
        $this->hasConnections = JooimDbcleanerTools::tableExists('connections');
        $this->hasSources = JooimDbcleanerTools::tableExists('connections_source');
        $this->hasPages = JooimDbcleanerTools::tableExists('connections_page');
        $this->hasOrders = JooimDbcleanerTools::tableExists('cart') && JooimDbcleanerTools::tableExists('orders');
        $tables = array('jooim_dbcleaner_pending_source', 'jooim_dbcleaner_traffic_daily',
            'jooim_dbcleaner_order_source_daily', 'jooim_dbcleaner_order_attribution');
        foreach (array('connections' => $this->hasConnections, 'connections_source' => $this->hasSources,
            'connections_page' => $this->hasPages) as $name => $exists) {
            if ($exists) {
                $tables[] = $name;
            }
        }
        $names = array_map(function ($name) {
            return $this->quote(_DB_PREFIX_.$name);
        }, $tables);
        $rows = $this->select('SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = '
            .$this->quote(_DB_NAME_).' AND engine = \'InnoDB\' AND table_name IN ('.implode(',', $names).')');
        if ((int) $rows[0]['total'] !== count($tables)) {
            throw new RuntimeException('Statistics aggregation requires transactional tables.');
        }
    }

    public function transactional(callable $operation)
    {
        $this->execute('START TRANSACTION');
        $commitStarted = false;
        try {
            if ($operation()) {
                $commitStarted = true;
                $this->execute('COMMIT');
                return true;
            }
        } catch (Throwable $error) {
            // Preserve the original driver code, even if rollback also fails.
            try {
                $this->execute('ROLLBACK');
            } catch (Throwable $ignored) {
                throw $error;
            }
            if (!$commitStarted && $error instanceof JooimDbcleanerDatabaseFailure && $error->getCode() === 1020) {
                throw new JooimDbcleanerRolledBackConflict($error->getMessage(), $error->getCode());
            }
            throw $error;
        }

        $this->execute('ROLLBACK');
        return false;
    }

    public function lockExpiredSourceIds($retentionDays, $batchSize)
    {
        // Lock the exact batch before the transaction makes any snapshot reads.
        $rows = $this->select('SELECT id_connections_source FROM `'._DB_PREFIX_.'connections_source`
            WHERE date_add < DATE_SUB(NOW(), INTERVAL '.(int) $retentionDays.' DAY)
            ORDER BY date_add ASC, id_connections_source ASC
            LIMIT '.(int) $batchSize.' FOR UPDATE');

        return array_map('intval', array_column($rows, 'id_connections_source'));
    }

    public function preserveSources(array $sourceIds)
    {
        if (!$this->hasConnections) {
            return;
        }
        $ids = $this->select('SELECT DISTINCT id_connections FROM `'._DB_PREFIX_.'connections_source`
            WHERE id_connections_source IN ('.implode(',', $sourceIds).')');
        if (!$ids) {
            return;
        }
        $records = array();
        foreach ($this->connectionRows(array_map('intval', array_column($ids, 'id_connections')), false) as $row) {
            if ($row['saved_source_type'] === null) {
                $records[] = array_merge(array((int) $row['id_connections'], $row['date_day']), $this->source($row));
            }
        }
        $this->insert('jooim_dbcleaner_pending_source', 'id_connections,date_day,source_type,source_domain,utm_source,utm_medium,utm_campaign',
            $records, 'id_connections = VALUES(id_connections)');
    }

    public function archiveConnections(array $ids)
    {
        $sources = array();
        $traffic = array();
        foreach ($this->connectionRows($ids, true) as $row) {
            $source = $this->source($row);
            $sources[(int) $row['id_connections']] = $source;
            $this->addTraffic($traffic, (int) $row['id_shop'], $row['date_day'], $source, 1, (int) $row['pageviews'], 0);
        }
        if ($sources && $this->hasOrders) {
            $this->archiveOrders(array_keys($sources), $sources, $traffic);
        }
        $this->insert('jooim_dbcleaner_traffic_daily', 'id_shop,date_day,source_type,source_domain,utm_source,utm_medium,utm_campaign,visits,pageviews,orders',
            array_values($traffic), 'visits = visits + VALUES(visits), pageviews = pageviews + VALUES(pageviews), orders = orders + VALUES(orders)');
        $this->execute('DELETE FROM `'._DB_PREFIX_.'jooim_dbcleaner_pending_source` WHERE id_connections IN ('.implode(',', $ids).')');
    }

    private function connectionRows(array $ids, $countPages)
    {
        $referrer = 'c.http_referer';
        $uri = "''";
        $join = '';
        if ($this->hasSources) {
            $join = 'LEFT JOIN `'._DB_PREFIX_.'connections_source` cs ON cs.id_connections_source = (
                SELECT first_source.id_connections_source FROM `'._DB_PREFIX_.'connections_source` first_source
                WHERE first_source.id_connections = c.id_connections ORDER BY first_source.id_connections_source LIMIT 1)';
            $referrer = "COALESCE(NULLIF(cs.http_referer, ''), c.http_referer)";
            $uri = 'cs.request_uri';
        }
        $pages = $countPages && $this->hasPages
            ? 'GREATEST(1, (SELECT COUNT(*) FROM `'._DB_PREFIX_.'connections_page` cp WHERE cp.id_connections = c.id_connections))'
            : '1';
        return $this->select('SELECT c.id_connections, c.id_shop, DATE(c.date_add) AS date_day,
                '.$referrer.' AS http_referer, '.$uri.' AS request_uri, '.$pages.' AS pageviews,
                p.source_type AS saved_source_type, p.source_domain, p.utm_source, p.utm_medium, p.utm_campaign
            FROM `'._DB_PREFIX_.'connections` c '.$join.'
            LEFT JOIN `'._DB_PREFIX_.'jooim_dbcleaner_pending_source` p ON p.id_connections = c.id_connections
            WHERE c.id_connections IN ('.implode(',', $ids).')
              AND c.date_add >= DATE_SUB(CURDATE(), INTERVAL '.$this->days.' DAY)');
    }

    private function source(array $row)
    {
        if ($row['saved_source_type'] !== null) {
            return array($row['saved_source_type'], $row['source_domain'], $row['utm_source'], $row['utm_medium'], $row['utm_campaign']);
        }
        $referrer = (string) $row['http_referer'];
        $uri = (string) $row['request_uri'];
        $domain = JooimDbcleanerTools::normalizeDomain($referrer);
        return array(JooimDbcleanerTools::detectSourceType($domain, $uri, $referrer), $domain,
            JooimDbcleanerTools::extractUtm($uri, 'utm_source'), JooimDbcleanerTools::extractUtm($uri, 'utm_medium'),
            JooimDbcleanerTools::extractUtm($uri, 'utm_campaign'));
    }

    private function archiveOrders(array $ids, array $sources, array &$traffic)
    {
        $rows = $this->select('SELECT o.id_order, o.id_shop, o.date_add, DATE(o.date_add) AS date_day, c.id_connections,
                COALESCE(co.iso_code, \'\') AS country_iso, COALESCE(cl.name, \'\') AS country_name
            FROM `'._DB_PREFIX_.'connections` c
            INNER JOIN `'._DB_PREFIX_.'cart` ca ON ca.id_guest = c.id_guest AND ca.id_shop = c.id_shop
            INNER JOIN `'._DB_PREFIX_.'orders` o ON o.id_cart = ca.id_cart AND o.id_shop = c.id_shop AND o.date_add >= c.date_add
            LEFT JOIN `'._DB_PREFIX_.'address` a ON a.id_address = o.id_address_delivery
            LEFT JOIN `'._DB_PREFIX_.'country` co ON co.id_country = a.id_country
            LEFT JOIN `'._DB_PREFIX_.'country_lang` cl ON cl.id_country = co.id_country AND cl.id_lang = '.(int) Configuration::get('PS_LANG_DEFAULT').'
            WHERE c.id_connections IN ('.implode(',', $ids).') AND c.id_guest > 0
              AND c.id_connections = (SELECT c2.id_connections FROM `'._DB_PREFIX_.'connections` c2
                  WHERE c2.id_guest = c.id_guest AND c2.id_shop = c.id_shop AND c2.date_add <= o.date_add
                  ORDER BY c2.date_add DESC, c2.id_connections DESC LIMIT 1)
              AND NOT EXISTS (SELECT 1 FROM `'._DB_PREFIX_.'jooim_dbcleaner_order_attribution` recorded WHERE recorded.id_order = o.id_order)');
        $attributions = array();
        $byCountry = array();
        foreach ($rows as $row) {
            $source = $sources[(int) $row['id_connections']];
            $shop = (int) $row['id_shop'];
            $attributions[] = array((int) $row['id_order'], $shop, $row['date_add'], $row['country_iso'], $row['country_name'], $source[0], $source[1]);
            $group = array($shop, $row['date_day'], $row['country_iso'], $row['country_name'], $source[0], $source[1]);
            $key = serialize($group);
            if (!isset($byCountry[$key])) {
                $byCountry[$key] = array_merge($group, array(0));
            }
            ++$byCountry[$key][6];
            $this->addTraffic($traffic, $shop, $row['date_day'], $source, 0, 0, 1);
        }
        $this->insert('jooim_dbcleaner_order_attribution', 'id_order,id_shop,date_add,country_iso,country_name,source_type,source_domain', $attributions);
        $this->insert('jooim_dbcleaner_order_source_daily', 'id_shop,date_day,country_iso,country_name,source_type,source_domain,orders',
            array_values($byCountry), 'orders = orders + VALUES(orders), country_name = VALUES(country_name)');
    }

    private function addTraffic(array &$groups, $shop, $day, array $source, $visits, $pageviews, $orders)
    {
        $values = array_merge(array($shop, $day), $source);
        $key = serialize($values);
        if (!isset($groups[$key])) {
            $groups[$key] = array_merge($values, array(0, 0, 0));
        }
        $groups[$key][7] += $visits;
        $groups[$key][8] += $pageviews;
        $groups[$key][9] += $orders;
    }

    private function insert($table, $columns, array $records, $onDuplicate = '')
    {
        // Keep multi-row writes small even when the cleanup batch is large.
        $columns = '`'.str_replace(',', '`,`', $columns).'`';
        foreach (array_chunk($records, 200) as $chunk) {
            $values = array();
            foreach ($chunk as $row) {
                $values[] = '('.implode(',', array_map(array($this, 'quote'), $row)).')';
            }
            $sql = 'INSERT INTO `'._DB_PREFIX_.$table.'` ('.$columns.') VALUES '.implode(',', $values);
            $this->execute($onDuplicate === '' ? $sql : $sql.' ON DUPLICATE KEY UPDATE '.$onDuplicate);
        }
    }

    private function quote($value)
    {
        return is_int($value) ? (string) $value : "'".pSQL((string) $value)."'";
    }

    private function select($sql)
    {
        try {
            $rows = $this->db->executeS($sql, true, false);
        } catch (Exception $error) {
            throw JooimDbcleanerDatabaseFailure::capture($this->db, $error);
        }
        if (!is_array($rows)) {
            throw JooimDbcleanerDatabaseFailure::capture($this->db);
        }
        return $rows;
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
}
