# Deferred capture media

A capture made with deferred media (`data-liberation-agent --defer-media`)
lists its media in `media-queue.json` (`data-liberation-agent/media-queue/v1`).
Its documents reference each file as `/deferred-media/<hash>/<name>`, and
`data-liberation media <capture>` downloads those files into the capture's
`website/deferred-media/` tree.

## Content import

Request-bundle intake reads the queue from the capture root:

- Files the queue lists stay out of the compile, the theme copy and the
  request-bundle media budget. Every other binary keeps the request-bundle
  limits.
- Each document reference to a queued file becomes the file's source URL
  (`originalUrl`, else `url`). The imported content works before any media
  is imported. Entries without a well-formed HTTP(S) source URL, or whose URL
  contains whitespace or HTML delimiters, are skipped with a WordPress debug
  notice.
- A box-tree sidecar bound to a document whose references changed is rebound
  to the new bytes, so Blocks Engine still accepts its layout evidence. A
  sidecar that did not match the captured document stays unmatched.
- A page whose plan names its featured image by source URL
  (`metadata.featured_image` with `source_url` and `alt`, and no
  `asset_token`) gets that one file imported now and set as its post
  thumbnail. The media stage reuses the attachment. If the URL is not queued,
  or its file is missing or cannot be imported, an image block with the source
  URL leads the post content instead, and the import report carries a
  `media_library_asset_unavailable` finding with the reason. All other queued
  media waits for the media stage.
- The completed import receipt carries a `media` block with the stage `ref`
  and the `pending` count.

Keep the capture directory in place until the media stage finishes.

## Media stage

```sh
wp static-site-importer media ssi-media-<hash> --batch=50
```

The matching `static-site-importer/media` ability takes `ref` and `batch`
(at most 500). Each run handles the following:

- It imports one batch of queue entries into the Media Library.
- It rewrites exact source URLs in `src`, `href`, `poster`, `data-src`,
  `srcset` candidates, and decoded block attribute values to attachment URLs.
  It does not replace text or partial URL matches in posts.
- On image blocks, it sets the attachment `id` and the `wp-image-<id>` class.

Repeat the run until `pending` is 0. Each receipt reports `pending`,
`imported` and `failed`; `failed` names each queue path once, with its
reason, such as `source_failed` or `file_missing`. A failed entry's content
keeps its source URL.

Progress is journaled in a non-autoloaded option, keyed by queue path:

- A stopped worker resumes from the same `ref`.
- Attachments carry their queue identity, so a batch that is interrupted
  before its journal write repeats without duplicating them.
- A lock file refuses a second worker for the same stage. The lock is
  released when a worker exits or is killed.
