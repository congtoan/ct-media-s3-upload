# Changelog

## 2.0.0 – 2026-11-29
- **Several buckets.** New dashboard page *Media S3 Buckets* (Network Admin → Settings on multisite, Settings on single sites): add, edit, enable/disable and remove buckets.
- Multisite: read-only *Settings → Media S3 Buckets* page in every site where the plugin is active (shows whether each bucket is used by that site, with a link to the network page).
- **Connection test before saving**: HeadBucket + write and delete a test file; Save is enabled only after a successful test and the server tests again on save.
- Per-bucket options: name, ACL (incl. bucket default for R2), prefix, path-style, delete objects on/off, sites (multisite).
- Secrets stored encrypted (libsodium, key derived from the WordPress AUTH salt).
- Uploads/deletes to all buckets run in parallel (timeouts: connect 10 s, request 120 s); one failing bucket does not block the others. Last success/error per bucket shown in the list.
- The 1.x bucket (`CT_MEDIA_S3_*` constants or `config-s3.php`) is imported automatically, once.
- Content-Type taken from the file extension (WordPress MIME list), falling back to `mime_content_type()`.
- Log lines include the bucket name: `S3 Upload Success [Name]: key`.
- Vietnamese translation updated.

## 1.7.0 – 2026-11-26
- Configuration can be defined with `CT_MEDIA_S3_*` constants in `wp-config.php` (recommended). Legacy `config-s3.php` still supported.
- Optional `CT_MEDIA_S3_ACL` and `CT_MEDIA_S3_PATH_STYLE`.
- No fatal error when `vendor/` or the configuration is missing: the plugin shows an admin notice and stays inactive.
- English comments and plugin header (author: Cong Toan); `config-s3.sample.php`; README, LICENSE.
- Translation-ready (text domain `ct-media-s3-upload`); Vietnamese translation and `.pot` template included. Admin notices are translated at display time (no early textdomain loading).
- No change in upload/delete behaviour.

## 1.6 – 2026-05-05
- Support the `media_overwrite_is_fake_delete` filter from *CT Media Overwrite by Filename*: on a fake delete, only thumbnails are removed and the main file is kept.
- Delete log with counters.

## 1.5 – 2025-09-07
- Upload the original file and all sizes to an S3-compatible bucket on `wp_update_attachment_metadata`.
- Cache object keys in `before_delete_post` and delete them in `delete_attachment` (database fallback).
