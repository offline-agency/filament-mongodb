<?php

namespace OfflineAgency\FilamentMongoDB\Contracts;

/**
 * Marker for a Filament Resource whose writes go through laravel-mongo-auto-sync.
 *
 * A Resource that does not implement it keeps the native Filament / Eloquent path, even in a panel where the
 * plugin enables Auto Sync. A Resource that implements it is never written through the native path: its
 * create and edit pages must use CreatesWithMongoAutoSync / EditsWithMongoAutoSync, its delete actions must be
 * SyncedDeleteAction / SyncedDeleteBulkAction, and the other write actions are refused before they run.
 */
interface SyncsWithMongoAutoSync {}
