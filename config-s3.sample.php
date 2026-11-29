<?php
/**
 * LEGACY (1.x) configuration file.
 * Since 2.0 buckets are managed in the dashboard (Settings → Media S3 Buckets).
 * On the first run of 2.x, a bucket found here (or in CT_MEDIA_S3_* constants in wp-config.php)
 * is imported into the bucket list once. After that this file is ignored and can be deleted.
 */

define( 'S3_ENDPOINT',   'https://us-ord-1.linodeobjects.com' ); // S3-compatible endpoint
define( 'S3_REGION',     'us-ord-1' );                           // region name expected by the endpoint
define( 'S3_ACCESS_KEY', 'YOUR_ACCESS_KEY' );
define( 'S3_SECRET_KEY', 'YOUR_SECRET_KEY' );
define( 'S3_BUCKET',     'your-bucket-name' );
