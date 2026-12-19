---
title: S3 bucket setup, retention, and restore
description: Recommended S3 bucket configuration, least-privilege IAM policy, 90-day versioned lifecycle rule, and WordPress VIP media restore procedure.
---

## Bucket configuration

Configure the destination bucket with:

- **Block Public Access**: all four settings enabled.
- **Bucket Versioning**: enabled.
- **Object Ownership**: Bucket owner enforced (ACLs disabled). The plugin never sends `x-amz-acl`.
- **Default Encryption**: SSE-S3 (`AES256`). The plugin also sends `x-amz-server-side-encryption: AES256` and `x-amz-storage-class: GLACIER_IR` by default.
- **Environment isolation**: use a separate bucket per environment (production, preprod, staging) or a distinct `s3_key_prefix` per environment. Never share the same bucket and key prefix across environments, because deleting a test site in staging would prune the same `blog_id` prefix in production.

## Lifecycle rule (90-day retention)

All three pruning cases—replaced files, deleted attachments, and deleted sites—work through one S3 mechanism: WordPress sends a plain delete (creating a delete marker and preserving data as a noncurrent version), and S3 purges noncurrent versions after 90 days (matching Glacier Instant Retrieval's 90-day minimum storage duration).

```json
{
  "Rules": [
    {
      "ID": "expire-noncurrent-versions-90-days",
      "Status": "Enabled",
      "Filter": {},
      "NoncurrentVersionExpiration": {
        "NoncurrentDays": 90
      },
      "Expiration": {
        "ExpiredObjectDeleteMarker": true
      },
      "AbortIncompleteMultipartUpload": {
        "DaysAfterInitiation": 7
      }
    }
  ]
}
```

## Least-privilege IAM policy for WordPress

WordPress only needs write, multipart-abort, list, and plain delete (delete marker) permissions. Do **not** grant `s3:GetObject` or `s3:DeleteObjectVersion` to the runtime credentials. If you configure `s3_key_prefix` (for example `prod/`), prepend that prefix to the `s3:prefix` condition and object `Resource` ARN below:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "ListUploadsPrefixes",
      "Effect": "Allow",
      "Action": [
        "s3:ListBucket"
      ],
      "Resource": "arn:aws:s3:::YOUR-BACKUP-BUCKET",
      "Condition": {
        "StringLike": {
          "s3:prefix": [
            "wp-content/uploads/sites/*"
          ]
        }
      }
    },
    {
      "Sid": "PutAndMarkDeleteObjects",
      "Effect": "Allow",
      "Action": [
        "s3:PutObject",
        "s3:AbortMultipartUpload",
        "s3:DeleteObject"
      ],
      "Resource": "arn:aws:s3:::YOUR-BACKUP-BUCKET/wp-content/uploads/*"
    }
  ]
}
```

Because `s3:DeleteObjectVersion` is withheld, even compromised WordPress credentials cannot destroy noncurrent versions inside the 90-day retention window, and the plugin's 500-delete safety cap parks mass deletions while keeping ongoing `put` backups running.

## What a PUT receipt proves

WordPress uses the same requests and writer permissions as before. The sender reads the case-insensitive `x-amz-version-id` only from a successful PutObject or final CompleteMultipartUpload response. A missing, empty or literal `null` value leaves `version_id` null. No HEAD, GET, version listing or extra permission is needed to produce receipts. The key and queue read filters use no S3 operations.

The sender counts and hashes the actual bytes in order without reopening or rewinding the file. Each successful part contributes once, even after inline retries. A known source length must match exactly. For unknown sizes, EOF defines the length. The multipart probe and chunks use bounded memory. Multipart completion requires a valid `CompleteMultipartUploadResult` with an ETag in its XML or response headers. A multipart ETag is opaque and cannot replace SHA-256. HTTP 200 with an S3 XML error can retry within the existing retry budget. A final error, invalid completion, aborted upload or lost lease emits no PUT confirmation.

Use a separate recovery worker to verify the recorded destination, key and exact version against the byte count and SHA-256. A version can disappear after confirmation. Missing evidence or an unversioned response cannot establish exact-version recovery. Leave database export, packaging, restore rehearsals, policy, billing, retention and deletion approval outside the writer. See [consumer persistence and reconciliation](writing-a-module.md#persisting-put-receipts).

## Restoring an active site to WordPress VIP

Keys mirror the VIP File System layout (`wp-content/uploads/sites/<blog_id>/...` for subsites, `wp-content/uploads/...` for the primary root site).

When building the archive for `vip import media`, preserve the `uploads/sites/<blog_id>/` directory structure inside the archive so VIP imports files into the subsite's directory rather than the root uploads folder:

1. With separate admin credentials that have `s3:GetObject` and `s3:ListBucket`, sync the subsite prefix into a matching `uploads/sites/<blog_id>/` tree and archive it from the parent directory:
   ```sh
   mkdir -p ./restore/uploads/sites/42
   aws s3 sync s3://YOUR-BACKUP-BUCKET/wp-content/uploads/sites/42/ ./restore/uploads/sites/42/
   tar -czf site-42-media.tar.gz -C ./restore uploads
   ```
2. Import into a target VIP environment (such as preprod) with VIP-CLI:
   ```sh
   vip @your-app.preprod import media ./site-42-media.tar.gz
   ```

## Restoring a deleted site within 90 days

After site deletion pruning runs, every object under `wp-content/uploads/sites/<blog_id>/` has a current **delete marker**, so a plain `aws s3 sync` returns nothing until the delete markers are removed (or noncurrent versions are downloaded explicitly).

With admin credentials that have `s3:ListBucketVersions`, `s3:GetObject`, and `s3:DeleteObjectVersion`:

1. List and remove the current delete markers under the site prefix (preview first before executing):
   ```sh
   aws s3api list-object-versions \
     --bucket YOUR-BACKUP-BUCKET \
     --prefix wp-content/uploads/sites/42/ \
     --query 'DeleteMarkers[?IsLatest==`true`].{Key:Key,VersionId:VersionId}' \
     --output json > delete-markers.json
   ```
2. After verifying `delete-markers.json`, remove those delete markers (either with `aws s3api delete-objects --delete '{"Objects": ...}'` in batches of 1,000, or by downloading the prior version IDs directly with `aws s3api get-object --version-id ...`), then run the `aws s3 sync` and `tar` steps above.

## Restoring a single deleted file within 90 days

With admin credentials that have `s3:ListBucketVersions` and `s3:DeleteObjectVersion`:

1. List object versions for the key to locate the delete marker's `VersionId`:
   ```sh
   aws s3api list-object-versions \
     --bucket YOUR-BACKUP-BUCKET \
     --prefix wp-content/uploads/sites/42/2026/12/logo.png
   ```
2. Delete only the delete marker version to make the previous version current again:
   ```sh
   aws s3api delete-object \
     --bucket YOUR-BACKUP-BUCKET \
     --key wp-content/uploads/sites/42/2026/12/logo.png \
     --version-id DELETE_MARKER_VERSION_ID
   ```
