# Deletions and recovery

Deleting a synchronised record has two parts: deleting the record itself, then cleaning up the copies and children that point to it. The second part can fail (a listener, the queue, the server). The bridge writes a journal first, so an interrupted cleanup can always be finished later.

## What a delete does

1. It checks the `onParentDelete` policies of the relationships.
2. It loads the complete stored record, on the record's own connection and within the Resource's scope. This matters when a table only selects a few columns, such as `id` and `title`.
3. It writes a journal entry in the record's MongoDB database.
4. It calls the record's own `delete()`, so model events, vetoes and Auto Sync's queue settings apply.
5. It marks the deletion as confirmed in the journal.
6. It removes the copies on related documents and the children set to be deleted with the record. For example, deleting a category clears `primary_category` on the articles that still point to it. In background mode, the removals run on the queue.
7. It checks that no such child is left, then closes the journal entry.

Edge cases:

- A `deleting` listener can veto the delete. Filament reports the failure and nothing changes.
- If a `deleted` listener throws after the record is gone, the bridge still runs the cleanup, then reports the exception.
- If a child refuses to be deleted, the bridge reports `IncompleteDeletionException` with the relationship and the keys left. A bulk delete counts that record as failed.
- Soft deletes are supported. Restore and force-delete actions are refused on synchronised Resources.
- A Resource whose query reads another collection is refused before anything is written.

## Recover an interrupted deletion

Preview what is pending. The list shows model, key, status, attempts and the last error.

```bash
php artisan filament-mongodb:resume-deletions --dry-run
```

Fix the cause, then finish the pending entries, oldest first. The record is rebuilt from the journal, so it may already be gone.

```bash
php artisan filament-mongodb:resume-deletions
```

For a named connection use `--connection`. When a context resolver switches databases behind one connection name, pass `--tenant` for each database.

```bash
php artisan filament-mongodb:resume-deletions --connection=tenant
php artisan filament-mongodb:resume-deletions --tenant=acme --tenant=globex
```

## What the command reports

| Report | What to do |
| --- | --- |
| `finished` or `finished, taken over` | Cleanup ran. With `finished, taken over`, a newer operation still owns the entry. |
| `in progress` or `changed, skipped` | Another operation owns or changed the entry. Let it finish. |
| `failed` | Read the saved error, fix the cause and run the command again. A child that refuses deletion must allow it first. |
| `not deleted` | The record is still there. Check that no paused worker can still delete it. Then `--forget-not-deleted` drops the entry. |
| `IncompleteDeletionException`: key in use by a replacement | A new document now uses the same key. Cleanup would also remove the new document's links, so the entry is kept. Compare the journaled attributes with the new document. Then either delete the new document outside the panel and run the command, or clean up what is left of the old one by hand and delete the journal entry. |
| `IncompleteDeletionException`: BSON key twin | A string key and an `ObjectId` with the same spelling both exist. Make the keys distinct before resuming. |

With background sync, keep failed jobs in durable storage. Once a removal job is dispatched, Laravel's queue owns it: use `php artisan queue:failed` and `php artisan queue:retry`. If the job could not even be dispatched, the journal entry stays and the command finishes it.

## The journal

Entries live in the `filament_mongodb_pending_deletions` collection of each database that holds synchronised records. An entry stores:

- the model class and the key with its exact BSON type;
- the connection and tenant context, and the Resource;
- the complete record attributes;
- the owning operation, status, lease expiry, attempts, timestamps and last error;
- `source_deleted`, set once the delete is confirmed;
- `superseded`, the snapshots of earlier operations it took over.

Each record has at most one entry. The integer `123` and the string `"123"` are different records with different entries. Entries written by earlier versions of the package are still recognised.

### Leases

Each operation claims its entry with a lease. While the lease is active, no other delete or resume can take the entry. After it expires, another operation can take over, and only the current owner can close the entry or mark it failed. A second bulk delete of the same record during the lease is reported as a failed record.

Set `filament-mongodb.deletion_lease_seconds` in `config/filament-mongodb.php` above your longest expected deletion, cleanup included. The default is 600 seconds.

### Reused keys

If a deletion stopped after deleting the record but before confirming it, and the key is then reused by a new document, the next deletion takes over the entry. The earlier snapshot is kept under `superseded`, and the cleanup also removes the old generation's copies once the key is gone. `--forget-not-deleted` refuses to drop an entry that still holds such a snapshot.

### String and ObjectId keys

A collection written by another MongoDB client can contain both a string of 24 hexadecimal characters and an `ObjectId` with the same spelling. Auto Sync's references cannot tell them apart, so synchronised updates and deletes refuse a literal string key in that format, and an `ObjectId` that has such a string twin. Generated `ObjectId` keys and other custom string keys work normally.
