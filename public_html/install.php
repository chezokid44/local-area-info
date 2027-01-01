<?php
// The web installer, for hosting without SSH. Open this page in a browser to set the site up,
// and again after uploading a new version to update the database.
// It does nothing without the code it writes to app/storage/install-code.txt, which only
// someone with access to the hosting account can read.
if (PHP_VERSION_ID < 80300) {
    exit('This site needs PHP 8.3 or later, and this package is using PHP ' . PHP_VERSION . '. Change the PHP version in your hosting control panel, then reload this page.');
}
if (!is_file(__DIR__ . '/../app/installer.php')) {
    exit('The "app" folder is missing. Upload it next to "public_html" (beside it, not inside it), then reload this page.');
}
require __DIR__ . '/../app/installer.php';
