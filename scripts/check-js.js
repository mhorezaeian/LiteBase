// Syntax-checks the inline <script> of the admin panel (no browser needed).
const fs = require('fs');
const html = fs.readFileSync('src/admin.html', 'utf8');
const m = html.match(/<script>([\s\S]*)<\/script>/);
if (!m) { console.error('admin.html: no <script> block found'); process.exit(1); }
try { new Function(m[1]); } catch (e) { console.error('admin.html: JavaScript syntax error: ' + e.message); process.exit(1); }
console.log('admin.html script: syntax OK');
