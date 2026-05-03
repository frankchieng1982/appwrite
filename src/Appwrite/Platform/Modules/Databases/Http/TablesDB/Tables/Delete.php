<?php

namespace Appwrite\Platform\Modules\Databases\Http\TablesDB\Tables;

use Appwrite\Event\Database as EventDatabase;
use Appwrite\Event\Event;
use Appwrite\Extend\Exception;
use Appwrite\Functions\DependencyChecker;
use Appwrite\Platform\Modules\Databases\Http\Databases\Collections\Delete as CollectionDelete;
use Appwrite\SDK\AuthType;
use Appwrite\SDK\ContentType;
use Appwrite\SDK\Method;
use Appwrite\SDK\Response as SDKResponse;
use Appwrite\Utopia\Response as UtopiaResponse;
use Utopia\Database\Database;
use Utopia\Database\Document;
use Utopia\Database\Validator\Authorization;
use Utopia\Database\Validator\UID;
use Utopia\Http\Adapter\Swoole\Response as SwooleResponse;
use Utopia\Validator\Boolean;

class Delete extends CollectionDelete
{
    public static function getName(): string
    {
        return 'deleteTable';
    }

    protected function getResponseModel(): string
    {
        return UtopiaResponse::MODEL_TABLE;
    }

    public function __construct()
    {
        $this
            ->setHttpMethod(self::HTTP_REQUEST_METHOD_DELETE)
            ->setHttpPath('/v1/tablesdb/:databaseId/tables/:tableId')
            ->desc('Delete table')
            ->groups(['api', 'database', 'schema'])
            ->label('scope', ['tables.write', 'collections.write'])
            ->label('resourceType', RESOURCE_TYPE_DATABASES)
            ->label('event', 'databases.[databaseId].tables.[tableId].delete')
            ->label('audits.event', 'table.delete')
            ->label('audits.resource', 'database/{request.databaseId}/table/{request.tableId}')
            ->label('sdk', new Method(
                namespace: $this->getSDKNamespace(),
                group: 'tables',
                name: self::getName(),
                description: '/docs/references/tablesdb/delete-table.md',
                auth: [AuthType::ADMIN, AuthType::KEY],
                responses: [
                    new SDKResponse(
                        code: SwooleResponse::STATUS_CODE_NOCONTENT,
                        model: UtopiaResponse::MODEL_NONE,
                    )
                ],
                contentType: ContentType::NONE
            ))
            ->param('databaseId', '', fn (Database $dbForProject) => new UID($dbForProject->getAdapter()->getMaxUIDLength()), 'Database ID.', false, ['dbForProject'])
            ->param('tableId', '', fn (Database $dbForProject) => new UID($dbForProject->getAdapter()->getMaxUIDLength()), 'Table ID.', false, ['dbForProject'])
            ->param('force', false, new Boolean(), 'Force deletion even if there are functions subscribed to events from this table.', true)
            ->inject('response')
            ->inject('dbForProject')
            ->inject('getDatabasesDB')
            ->inject('queueForDatabase')
            ->inject('queueForEvents')
            ->inject('authorization')
            ->inject('project')
            ->callback($this->action(...));
    }

    public function action(string $databaseId, string $tableId, bool $force, UtopiaResponse $response, Database $dbForProject, callable $getDatabasesDB, EventDatabase $queueForDatabase, Event $queueForEvents, Authorization $authorization, Document $project): void
    {
        $database = $authorization->skip(fn () => $dbForProject->getDocument('databases', $databaseId));
        if ($database->isEmpty()) {
            throw new Exception(Exception::DATABASE_NOT_FOUND, params: [$databaseId]);
        }

        $table = $dbForProject->getDocument('database_' . $database->getSequence(), $tableId);
        if ($table->isEmpty()) {
            throw new Exception($this->getNotFoundException(), params: [$tableId]);
        }

        $dependencyChecker = new DependencyChecker();
        $dependencies = $dependencyChecker->checkTableDeletionDependencies(
            databaseId: $databaseId,
            tableId: $tableId,
            dbForProject: $dbForProject,
            database: $database
        );

        if ($dependencies['hasDependencies'] && !$force) {
            $projectId = $project->getId();
            $region = $project->getAttribute('region', 'default');

            $exception = new Exception(Exception::RESOURCE_DELETE_CONFLICT);
            $exception->setContext('functions', $dependencies['functions']);

            foreach ($dependencies['functions'] as $function) {
                $functionId = $function['id'];
                $functionUrl = "/console/project-{$region}-{$projectId}/functions/function-{$functionId}";
                $exception->addCTA(
                    label: 'View Function: ' . ($function['name'] ?: $functionId),
                    url: $functionUrl
                );
            }

            throw $exception;
        }

        if (!$dbForProject->deleteDocument('database_' . $database->getSequence(), $tableId)) {
            $type = $this->getContext();
            throw new Exception(Exception::GENERAL_SERVER_ERROR, "Failed to remove $type from DB");
        }

        $dbForDatabases = $getDatabasesDB($database);
        $dbForDatabases->purgeCachedCollection('database_' . $database->getSequence() . '_collection_' . $table->getSequence());

        $queueForDatabase
            ->setType(DATABASE_TYPE_DELETE_COLLECTION)
            ->setDatabase($database)
            ->setTable($table);

        $queueForEvents
            ->setParam('databaseId', $databaseId)
            ->setContext('database', $database)
            ->setParam($this->getEventsParamKey(), $table->getId())
            ->setPayload($response->output($table, $this->getResponseModel()));

        $response->noContent();
    }
}
