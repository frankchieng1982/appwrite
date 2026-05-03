<?php

namespace Appwrite\Functions;

use Appwrite\Event\Event;
use Utopia\Database\Database;
use Utopia\Database\Document;
use Utopia\Database\Query;

class DependencyChecker
{
    /**
     * Check if there are any functions subscribed to events related to the deletion of a resource.
     *
     * @param string $eventPattern The event pattern (e.g., 'buckets.[bucketId].delete', 'databases.[databaseId].tables.[tableId].delete')
     * @param array $params The parameters to replace in the event pattern (e.g., ['bucketId' => 'myBucket'])
     * @param Database $dbForProject The project database instance
     * @param ?Document $database Optional database document for databases events
     * @return array{hasDependencies: bool, functions: array<array{id: string, name: string, events: array<string>}>}
     */
    public function checkDeletionDependencies(
        string $eventPattern,
        array $params,
        Database $dbForProject,
        ?Document $database = null
    ): array {
        $generatedEvents = Event::generateEvents($eventPattern, $params, $database);

        $matchingFunctions = [];
        $limit = 100;
        $sum = 100;
        $offset = 0;

        while ($sum >= $limit) {
            $functions = $dbForProject->getAuthorization()->skip(fn () => $dbForProject->find('functions', [
                Query::limit($limit),
                Query::offset($offset),
                Query::orderAsc('$sequence'),
            ]));

            $sum = count($functions);
            $offset = $offset + $limit;

            foreach ($functions as $function) {
                $functionEvents = $function->getAttribute('events', []);
                if (empty($functionEvents)) {
                    continue;
                }

                $matchingEvents = array_intersect($generatedEvents, $functionEvents);
                if (!empty($matchingEvents)) {
                    $matchingFunctions[] = [
                        'id' => $function->getId(),
                        'name' => $function->getAttribute('name', ''),
                        'events' => array_values($matchingEvents),
                    ];
                }
            }
        }

        return [
            'hasDependencies' => !empty($matchingFunctions),
            'functions' => $matchingFunctions,
        ];
    }

    /**
     * Check deletion dependencies for a storage bucket.
     *
     * @param string $bucketId The bucket ID
     * @param Database $dbForProject The project database instance
     * @return array{hasDependencies: bool, functions: array<array{id: string, name: string, events: array<string>}>}
     */
    public function checkBucketDeletionDependencies(
        string $bucketId,
        Database $dbForProject
    ): array {
        return $this->checkDeletionDependencies(
            'buckets.[bucketId].delete',
            ['bucketId' => $bucketId],
            $dbForProject
        );
    }

    /**
     * Check deletion dependencies for a database table.
     *
     * @param string $databaseId The database ID
     * @param string $tableId The table ID
     * @param Database $dbForProject The project database instance
     * @param ?Document $database Optional database document
     * @return array{hasDependencies: bool, functions: array<array{id: string, name: string, events: array<string>}>}
     */
    public function checkTableDeletionDependencies(
        string $databaseId,
        string $tableId,
        Database $dbForProject,
        ?Document $database = null
    ): array {
        return $this->checkDeletionDependencies(
            'databases.[databaseId].tables.[tableId].delete',
            ['databaseId' => $databaseId, 'tableId' => $tableId],
            $dbForProject,
            $database
        );
    }

    /**
     * Check deletion dependencies for a database collection (legacy API).
     *
     * @param string $databaseId The database ID
     * @param string $collectionId The collection ID
     * @param Database $dbForProject The project database instance
     * @param ?Document $database Optional database document
     * @return array{hasDependencies: bool, functions: array<array{id: string, name: string, events: array<string>}>}
     */
    public function checkCollectionDeletionDependencies(
        string $databaseId,
        string $collectionId,
        Database $dbForProject,
        ?Document $database = null
    ): array {
        return $this->checkDeletionDependencies(
            'databases.[databaseId].collections.[collectionId].delete',
            ['databaseId' => $databaseId, 'collectionId' => $collectionId],
            $dbForProject,
            $database
        );
    }
}
