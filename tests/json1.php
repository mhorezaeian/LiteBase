<?php
// CI helper: fails if this PHP build's SQLite lacks JSON1 (LiteBase needs json_each / json_array_length).
$p = new PDO('sqlite::memory:');
$p->query("SELECT json_array_length('[1]')");
$p->query("SELECT value FROM json_each('[1,2]')");
echo "json1 ok\n";
