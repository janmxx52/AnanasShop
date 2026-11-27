
<?php

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$dumpPath = __DIR__.'/../database/ananas_fashion_mysql_tidb.sql';

$tables = [
    'categories',
    'brands',
    'products',
    'product_variants',
    'product_images',
];

if (! file_exists($dumpPath)) {
    exit("Backup SQL file not found.\n");
}

$connection = DB::connection();

// Safety check: do not restore if target tables contain data.
foreach ($tables as $table) {
    $count = $connection->table($table)->count();

    if ($count > 0) {
        exit("STOP: Table {$table} already contains {$count} rows.\n");
    }
}

$sql = file_get_contents($dumpPath);

// Split SQL statements while respecting quoted strings.
$statements = [];
$current = '';
$quote = null;
$escaped = false;

for ($i = 0; $i < strlen($sql); $i++) {
    $char = $sql[$i];

    if ($escaped) {
        $current .= $char;
        $escaped = false;

        continue;
    }

    if ($quote !== null) {
        $current .= $char;

        if ($char === '\\' && $quote !== '`') {
            $escaped = true;

            continue;
        }

        if ($char === $quote) {
            // Handle doubled quote characters.
            if (isset($sql[$i + 1]) && $sql[$i + 1] === $quote) {
                $current .= $sql[++$i];
            } else {
                $quote = null;
            }
        }

        continue;
    }

    if ($char === "'" || $char === '"' || $char === '`') {
        $quote = $char;
        $current .= $char;

        continue;
    }

    if ($char === ';') {
        $statements[] = trim($current);
        $current = '';

        continue;
    }

    $current .= $char;
}

if (trim($current) !== '') {
    $statements[] = trim($current);
}

// Select only INSERT statements for catalog tables.
$selected = [];

foreach ($statements as $statement) {
    if (preg_match('/^\s*INSERT\s+INTO\s+`?([a-zA-Z0-9_]+)`?/i', $statement, $matches)) {
        $table = strtolower($matches[1]);

        if (in_array($table, $tables, true)) {
            $selected[] = $statement;
        }
    }
}

if (empty($selected)) {
    exit("No catalog INSERT statements found in backup.\n");
}

echo 'Found '.count($selected)." catalog INSERT statements.\n";

$connection->statement('SET FOREIGN_KEY_CHECKS = 0');

try {
    foreach ($selected as $index => $statement) {
        $connection->unprepared($statement);
        echo 'Imported statement '.($index + 1).'/'.count($selected)."\n";
    }
} finally {
    $connection->statement('SET FOREIGN_KEY_CHECKS = 1');
}

echo "\nRESTORE COMPLETED\n\n";

foreach ($tables as $table) {
    echo $table.': '.$connection->table($table)->count()." rows\n";
}
