# CT Media S3 Upload

Mirror every WordPress media upload (original file + every generated thumbnail size) to **one or more S3-compatible buckets**, and delete it there when the attachment is deleted. Buckets are added, tested, edited, disabled and removed **in the dashboard**.

Built for sites that already offload media with [Media Cloud](https://wordpress.org/plugins/ilab-media-tools/) (which supports **one** bucket) but need **copies in other regions**. Example: Media Cloud writes to Linode Singapore, this plugin writes the same keys to Linode Chicago (and any other bucket you add), and a Cloudflare Worker serves visitors from the nearest bucket. It also works on its own, without Media Cloud.

- Same object key as the path inside `wp-content/uploads/` (e.g. `2024/05/photo.jpg`, `custom/folder/photo-300x200.jpg`), optionally under a per-bucket prefix.
- Uploads on `wp_update_attachment_metadata` (priority **20**, i.e. *before* Media Cloud's priority 1000, which may delete the local file after offloading). All buckets are uploaded **in parallel**; a failing bucket never blocks the others.
- Deletes on `delete_attachment` (object keys are collected in `before_delete_post`, with a database fallback), only in buckets with **Delete objects** on.
- Does **not** modify attachment data or URLs.
- Works with WordPress multisite and with custom upload folders (e.g. the [Custom Upload Folder](https://wordpress.org/plugins/custom-upload-folder/) plugin).
- Companion plugin: [CT Media Overwrite by Filename](https://github.com/congtoan/ct-media-overwrite-by-filename). Overwriting re-uploads to every bucket. Supports its `media_overwrite_is_fake_delete` filter (delete thumbnails only, keep the main file).

## Requirements
- PHP 7.4+ with sodium (bundled since PHP 7.2)
- [AWS SDK for PHP](https://github.com/aws/aws-sdk-php) v3 (installed with Composer into `vendor/`)
- S3-compatible buckets: AWS S3, Linode/Akamai Object Storage, DigitalOcean Spaces, Wasabi, Cloudflare R2, MinIO...

## Installation
1. Download the release zip that **includes `vendor/`**, or clone the repo and run:
   ```bash
   cd wp-content/plugins/ct-media-s3-upload
   composer install --no-dev
   ```
2. Activate the plugin on each site whose uploads should be copied (or network-activate). On multisite it must at least be active on the **main site**, which hosts the settings page.
3. Open **Settings → Media S3 Buckets** (multisite: **Network Admin → Settings → Media S3 Buckets**) and add your buckets.
   On multisite, each site's own **Settings → Media S3 Buckets** shows the same list read-only (with "Used by this site" / "Not used by this site") and links to the network page.

If `vendor/` is missing, the plugin does nothing and shows an admin notice instead of breaking the site.

## Managing buckets
| Field | Notes |
|---|---|
| Name | Shown in the list and in log lines (`S3 Upload Success [Name]: key`) |
| Endpoint, Region, Bucket | e.g. `https://us-ord-1.linodeobjects.com`, `us-ord-1`, `cdn.example.com`. Cloudflare R2: region `auto` |
| Access key, Secret key | The secret is stored **encrypted** (libsodium, key derived from the WordPress `AUTH_KEY`/`AUTH_SALT`) and never shown again. Leave it empty when editing to keep it |
| ACL | `public-read` (default), `private`, or bucket default (no ACL header, needed for R2) |
| Prefix | Optional folder inside the bucket. Keep empty when a CDN expects the same paths in every bucket |
| Path-style | On for Linode, MinIO... |
| Delete objects | Delete files in this bucket when an attachment is deleted |
| Sites (multisite) | All sites, or selected sites only |

**Test connection** checks the bucket (`HeadBucket`), writes a small file to `.ct-media-s3-test/` with the chosen ACL and deletes it. **Save** is enabled only after a successful test, and the server tests again when saving. The list shows when each bucket last succeeded or failed (hover the error for the message).

Disable keeps the bucket in the list but stops copying to it. Delete removes it from the list; files already in the bucket are **not** deleted.

> If you change the WordPress salts (`AUTH_KEY`, `AUTH_SALT`), stored secrets can no longer be decrypted: the list shows a warning and you need to enter those secret keys again. Uploads to such a bucket fail (logged), other buckets keep working.

## Upgrading from 1.x
On the first run of 2.x the bucket configured with the `CT_MEDIA_S3_*` constants in `wp-config.php` or in `config-s3.php` is imported into the bucket list (once, network-wide, labelled "imported from the 1.x configuration"). Behaviour stays the same: same bucket, same keys, same ACL, delete on.
After checking the list you can remove `config-s3.php` / the constants; they are no longer read.

## How it works
| WordPress event | Action on each enabled bucket |
|---|---|
| Upload / regenerate / overwrite (`wp_update_attachment_metadata`) | `PutObject` original + all sizes |
| Attachment deleted (`delete_attachment`) | `DeleteObject` original + all sizes (buckets with Delete objects on) |
| Fake delete (`media_overwrite_is_fake_delete` returns true) | Delete thumbnails only |

Logs go to the PHP error log (`S3 Upload Success [Name]: ...`, `S3 Upload Error [Name]: ...`, `S3 Delete ...`).

Data is stored in network options (`wp_sitemeta` on multisite, `wp_options` otherwise): `ct_media_s3_buckets` and `ct_media_s3_status`.

## Notes
- Only the attached file and the sizes listed in metadata are mirrored. `original_image` (the full-size original kept by WordPress for images larger than the big-image threshold) is not mirrored.
- Media uploaded **before** a bucket was added is not copied. Use a bucket-to-bucket sync tool (e.g. `rclone sync`) once.

## Development
`tests/server-test.php` is an integration test for a **test site** (it uploads, overwrites and deletes real objects under the prefixes `_test-ct-s3/` and `_test-ct-s3b/`, and cleans up). See the header of the file.

## Translations
Translation-ready (text domain `ct-media-s3-upload`, folder `languages/`). Included: English (default), Vietnamese (`vi`).
To add a language, translate `languages/ct-media-s3-upload.pot` into `ct-media-s3-upload-{locale}.po/.mo`.

## Changelog
See [CHANGELOG.md](CHANGELOG.md).

## Author
[Cong Toan](https://github.com/congtoan)

## License
GPL-2.0-or-later. See [LICENSE](LICENSE).
