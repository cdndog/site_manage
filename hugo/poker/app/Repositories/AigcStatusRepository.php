<?php

namespace App\Repositories;

use App\Database;

class AigcStatusRepository
{
    const TABLE = 'aigc_status';

    public static function ensureTable()
    {
        if (Database::isPg()) {
            Database::connection()->exec('CREATE TABLE IF NOT EXISTS "aigc_status" ('
                . '"ctx_id" TEXT PRIMARY KEY, "keyword" TEXT, "lang" TEXT, "pubdomain" TEXT, "createAt" TEXT, "publishAt" TEXT, "search_text" TEXT)');
            $hasSearch = Database::fetchOne("SELECT 1 FROM information_schema.columns WHERE table_name='aigc_status' AND column_name='search_text'");
            if ($hasSearch === null) {
                Database::connection()->exec('ALTER TABLE "aigc_status" ADD COLUMN IF NOT EXISTS "search_text" TEXT');
            }
            Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_publishAt" ON "aigc_status" ("publishAt" DESC)');
            Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_pubdomain" ON "aigc_status" ("pubdomain")');
            Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_lang" ON "aigc_status" ("lang")');
            Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_keyword" ON "aigc_status" ("keyword")');
            Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_search" ON "aigc_status" ("search_text")');
            return;
        }
        Database::connection()->exec('CREATE TABLE IF NOT EXISTS "aigc_status" ('
            . '"ctx_id" TEXT PRIMARY KEY, "keyword" TEXT, "lang" TEXT, "pubdomain" TEXT, "createAt" TEXT, "publishAt" TEXT, "search_text" TEXT'
            . ') WITHOUT ROWID');
        Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_publishAt" ON "aigc_status" ("publishAt" DESC)');
        Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_pubdomain" ON "aigc_status" ("pubdomain")');
        Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_lang" ON "aigc_status" ("lang")');
        Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_keyword" ON "aigc_status" ("keyword")');
        $hasSearch = Database::connection()->querySingle('SELECT 1 FROM pragma_table_info("aigc_status") WHERE name="search_text"');
        if (!$hasSearch) {
            Database::connection()->exec('ALTER TABLE "aigc_status" ADD COLUMN "search_text" TEXT');
            Database::connection()->exec('UPDATE "aigc_status" SET "search_text"=lower("ctx_id"||"|"||"keyword"||"|"||"lang"||"|"||"pubdomain"||"|"||"createAt"||"|"||"publishAt")');
        }
        Database::connection()->exec('CREATE INDEX IF NOT EXISTS "idx_aigc_search" ON "aigc_status" ("search_text")');
    }

    public static function search($search, $page, $perPage, $sort = 'publishAt', $order = 'desc')
    {
        self::ensureTable();
        $allowedSort = ['ctx_id', 'keyword', 'lang', 'pubdomain', 'createAt', 'publishAt'];
        if (!in_array($sort, $allowedSort, true)) {
            $sort = 'publishAt';
        }
        $order = strtolower($order) === 'asc' ? 'ASC' : 'DESC';
        // 空搜索走覆盖索引的 COUNT，无需 LIKE
        if ($search === '') {
            $row = Database::fetchOne('SELECT COUNT(*) as cnt FROM "' . self::TABLE . '"');
            $total = $row ? (int)$row['cnt'] : 0;
            $offset = ($page - 1) * $perPage;
            $sql = 'SELECT * FROM "' . self::TABLE . '" ORDER BY "' . $sort . '" ' . $order . ' LIMIT :limit OFFSET :offset';
            $rows = Database::fetchAll($sql, [':limit' => $perPage, ':offset' => $offset]);
            return ['rows' => $rows, 'total' => $total];
        }
        // 直接对各列拼接检索：search_text 列只在建列时回填过一次，新增/修改的记录
        // 不会维护它（且任一列为 NULL 时拼接结果为 NULL），导致按发布域名等列搜不到。
        // COALESCE 防 NULL，lower() 保证 SQLite / PostgreSQL 都大小写不敏感。
        $where = ' WHERE lower('
            . 'COALESCE("pubdomain", \'\') || \'|\' || COALESCE("keyword", \'\') || \'|\' || '
            . 'COALESCE("lang", \'\') || \'|\' || COALESCE("ctx_id", \'\') || \'|\' || '
            . 'COALESCE("createAt", \'\') || \'|\' || COALESCE("publishAt", \'\')'
            . ') LIKE :s';
        $params = [':s' => '%' . strtolower($search) . '%'];
        $countSql = 'SELECT COUNT(*) as cnt FROM "' . self::TABLE . '"' . $where;
        $row = Database::fetchOne($countSql, $params);
        $total = $row ? (int)$row['cnt'] : 0;
        if ($total === 0) {
            return ['rows' => [], 'total' => 0];
        }
        $offset = ($page - 1) * $perPage;
        if ($offset >= $total) {
            return ['rows' => [], 'total' => $total];
        }
        $sql = 'SELECT * FROM "' . self::TABLE . '"' . $where . ' ORDER BY "' . $sort . '" ' . $order . ' LIMIT :limit OFFSET :offset';
        $params[':limit'] = $perPage;
        $params[':offset'] = $offset;
        $rows = Database::fetchAll($sql, $params);
        return ['rows' => $rows, 'total' => $total];
    }

    public static function all()
    {
        self::ensureTable();
        return Database::fetchAll('SELECT * FROM "' . self::TABLE . '" ORDER BY "publishAt" DESC');
    }

    /**
     * 流式重写 seodata/aigc_status.json 缓存：逐行游标读取 + 分段写文件，
     * 整表不驻留内存（旧行为 fetchAll + 一次性 json_encode，行数大时撑爆 memory_limit）。
     */
    public static function writeCacheFile(string $file): void
    {
        self::ensureTable();
        $tmp = $file . '.tmp';
        $fp = @fopen($tmp, 'wb');
        if ($fp === false) {
            throw new \RuntimeException('无法写入缓存临时文件: ' . $tmp);
        }
        try {
            fwrite($fp, '[');
            $first = true;
            foreach (Database::each('SELECT * FROM "' . self::TABLE . '" ORDER BY "publishAt" DESC') as $row) {
                fwrite($fp, ($first ? '' : ',') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $first = false;
                unset($row);
            }
            fwrite($fp, ']');
        } finally {
            fclose($fp);
        }
        @rename($tmp, $file);
    }
}
