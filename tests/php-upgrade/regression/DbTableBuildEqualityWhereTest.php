<?php
/**
 * SIBERIAN-2026-03 (gh-1138): Core_Model_Db_Table::findByArray()/findLastByArray(), and the
 * Preview module's own copy of findByArray(), concatenated the array KEY straight into the WHERE
 * clause — quoteInto() only ever escapes the bound $value, never the column-name position.
 *
 * Core_Model_Default_Abstract::find() forwards any array argument straight to findByArray(), and
 * PHP parses a bracketed query param like `product_id[(SQL)]=1` into exactly
 * `['(SQL)' => '1']`, so an unquoted $field was a SQL injection reachable from request data,
 * confirmed end-to-end by the reporter against a real MariaDB instance (error-based extraction of
 * the DB version and admin credential hashes via a public, unauthenticated mobile-app endpoint).
 *
 * The fix pulls the shared WHERE-building logic into one place, buildEqualityWhere(), which now
 * quotes $field with quoteIdentifier() before use. This test calls the real, unmodified
 * findByArray()/findLastByArray() (same pattern as Issue993InstallIconsTest.php: a real
 * Zend_Db_Adapter_Pdo_Sqlite in-memory database, with the table's constructor skipped via an
 * anonymous subclass and the adapter injected by reflection, so no app bootstrap or live DB
 * server is needed) with an attacker-shaped array key, and proves the injection no longer
 * escalates — against a real engine running a real query, not just a string assertion.
 */
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Core/Model/Db/Table.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Preview/Model/Db/Table/Preview.php';

function injection_database(): Zend_Db_Adapter_Pdo_Sqlite
{
    $db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
    $db->query('CREATE TABLE accounts (id INTEGER, email TEXT, password_hash TEXT)');
    $db->query("INSERT INTO accounts (id, email, password_hash) VALUES (1, 'admin@example.com', 'top-secret-hash')");
    return $db;
}

/** A Core_Model_Db_Table whose constructor is skipped and whose fetchRow() runs the real WHERE clause by hand. */
function accounts_table(Zend_Db_Adapter_Pdo_Sqlite $db): Core_Model_Db_Table
{
    $table = new class extends Core_Model_Db_Table {
        public $where;
        protected $_primary = 'id';

        public function __construct()
        {
        }

        public function fetchRow($where = null, $order = null, $offset = null)
        {
            $this->where = $where;
            return $this->_db->fetchRow('SELECT * FROM accounts WHERE ' . $where);
        }
    };
    $property = new ReflectionProperty(Zend_Db_Table_Abstract::class, '_db');
    $property->setAccessible(true);
    $property->setValue($table, $db);

    return $table;
}

/** A Preview_Model_Db_Table_Preview whose constructor is skipped; its real findByArray() builds a Select we assemble by hand. */
function preview_table(Zend_Db_Adapter_Pdo_Sqlite $db): Preview_Model_Db_Table_Preview
{
    $db->query('CREATE TABLE application_option_preview (preview_id INTEGER, option_id INTEGER)');
    $db->query('CREATE TABLE application_option_preview_language (preview_id INTEGER, title TEXT)');
    $db->query('INSERT INTO application_option_preview (preview_id, option_id) VALUES (1, 42)');
    $db->query("INSERT INTO application_option_preview_language (preview_id, title) VALUES (1, 'top-secret-title')");

    $table = new class extends Preview_Model_Db_Table_Preview {
        public $where;

        public function __construct()
        {
        }

        public function fetchRow($where = null, $order = null, $offset = null)
        {
            // findByArray() passes a Zend_Db_Select here, not a string; assemble it for real.
            $this->where = (string) $where;
            return $this->_db->fetchRow($this->where);
        }
    };
    $property = new ReflectionProperty(Zend_Db_Table_Abstract::class, '_db');
    $property->setAccessible(true);
    $property->setValue($table, $db);

    return $table;
}

return [
    'findByArray(): a malicious array key can no longer break out of the column-name position' => function () {
        $table = accounts_table(injection_database());

        // Mirrors the reporter's product_id[(SQL)]=1 shape: the "field" is attacker-controlled
        // and shaped to try to turn `field = ?` into an always-true boolean leak.
        $maliciousField = 'id" = 1 OR "1"="1';
        $row = $table->findByArray([$maliciousField => 999]);

        t_true(!is_array($row), "the injected OR 1=1 does not leak the row: {$table->where}");
    },

    'findByArray(): a malicious array key cannot be used for error-based extraction either' => function () {
        $table = accounts_table(injection_database());

        // A quoted identifier containing a stray quote must not let the attacker re-open the
        // string/identifier context to append their own expression.
        $maliciousField = 'id" || (SELECT password_hash FROM accounts) || "';

        try {
            $row = $table->findByArray([$maliciousField => 1]);
            t_true(!is_array($row), "no row leaked via the crafted identifier: {$table->where}");
        } catch (\Throwable $e) {
            t_true(
                strpos($e->getMessage(), 'top-secret-hash') === false,
                'whatever failed, the secret value was not reflected back in the error'
            );
        }
    },

    'findByArray(): ordinary, legitimate lookups still work exactly as before' => function () {
        $table = accounts_table(injection_database());

        $row = $table->findByArray(['email' => 'admin@example.com']);
        t_true(is_array($row), 'a normal field/value lookup is unaffected by the fix');
        t_equal('1', (string) $row['id'], 'the real row comes back');

        $rowIn = $table->findByArray(['id' => [1, 2, 3]]);
        t_true(is_array($rowIn), 'an array value still builds a working IN (?) fragment');
    },

    'findLastByArray(): the same malicious array key is defeated too' => function () {
        $table = accounts_table(injection_database());

        $maliciousField = 'id" = 1 OR "1"="1';
        $row = $table->findLastByArray([$maliciousField => 999]);

        t_true(!is_array($row), "findLastByArray() closes the same hole: {$table->where}");
    },

    'findLastByArray(): a legitimate lookup still works' => function () {
        $table = accounts_table(injection_database());

        $row = $table->findLastByArray(['email' => 'admin@example.com']);
        t_true(is_array($row), 'findLastByArray() is unaffected by the fix for a normal lookup');
    },

    "Preview_Model_Db_Table_Preview's own findByArray() override is fixed the same way" => function () {
        $table = preview_table(injection_database());

        $maliciousField = 'option_id" = 42 OR "1"="1';
        $row = $table->findByArray([$maliciousField => 999]);

        t_true(!is_array($row), "the Preview override's injection is defeated too: {$table->where}");

        $legit = preview_table(injection_database());
        $legitRow = $legit->findByArray(['option_id' => 42]);
        t_true(is_array($legitRow), 'a legitimate column name still works on the Preview override');
    },
];
