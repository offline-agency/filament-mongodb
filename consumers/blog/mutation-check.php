<?php

/*
 * Mutation used by consumers/blog/mutation-check.sh: in a copy of an installed consumer, the bridge's
 * updateWithSync() call becomes a plain save of the same fields (multilingual values merged as Auto Sync merges
 * them), so only the propagation to the target copies is lost.
 *
 *   php mutation-check.php <path to vendor/offline-agency/filament-mongodb/src/AutoSync/MongoAutoSyncDriver.php>
 */

$file = $argv[1];
$source = file_get_contents($file);

$original = <<<'PHP'
        return $record->updateWithSync(new Request, RelationshipPayload::build($record, $data, creating: false), ['request_type' => 'partial']);
PHP;

$mutant = <<<'PHP'
        // MUTANT: plain save, no Auto Sync
        foreach ($data as $key => $value) {
            if (! array_key_exists($key, $record->getMongoRelation())) {
                $item = $record->getItems()[$key] ?? [];
                $record->setAttribute($key, \OfflineAgency\MongoAutoSync\Helpers\SyncHelper::isML($item) ? \OfflineAgency\MongoAutoSync\Helpers\SyncHelper::ml((array) ($record->getAttribute($key) ?? []), $value) : $value);
            }
        }
        $record->save();

        return $record;
PHP;

if (substr_count($source, $original) !== 1) {
    fwrite(STDERR, "The updateWithSync() call to mutate was not found exactly once in {$file}\n");
    exit(1);
}

file_put_contents($file, str_replace($original, $mutant, $source));
echo "mutated {$file}\n";
