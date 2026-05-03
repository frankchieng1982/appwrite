<?php

namespace Appwrite\Platform\Modules\Storage\Http\Buckets;

use Appwrite\Event\Delete as DeleteEvent;
use Appwrite\Event\Event;
use Appwrite\Extend\Exception;
use Appwrite\Functions\DependencyChecker;
use Appwrite\SDK\AuthType;
use Appwrite\SDK\ContentType;
use Appwrite\SDK\Method;
use Appwrite\SDK\Response as SDKResponse;
use Appwrite\Utopia\Response;
use Utopia\Database\Database;
use Utopia\Database\Document;
use Utopia\Database\Validator\UID;
use Utopia\Platform\Action;
use Utopia\Platform\Scope\HTTP;
use Utopia\Validator\Boolean;

class Delete extends Action
{
    use HTTP;

    public static function getName()
    {
        return 'deleteBucket';
    }

    public function __construct()
    {
        $this
            ->setHttpMethod(Action::HTTP_REQUEST_METHOD_DELETE)
            ->setHttpPath('/v1/storage/buckets/:bucketId')
            ->desc('Delete bucket')
            ->groups(['api', 'storage'])
            ->label('scope', 'buckets.write')
            ->label('resourceType', RESOURCE_TYPE_BUCKETS)
            ->label('audits.event', 'bucket.delete')
            ->label('event', 'buckets.[bucketId].delete')
            ->label('audits.resource', 'bucket/{request.bucketId}')
            ->label('sdk', new Method(
                namespace: 'storage',
                group: 'buckets',
                name: 'deleteBucket',
                description: '/docs/references/storage/delete-bucket.md',
                auth: [AuthType::ADMIN, AuthType::KEY],
                responses: [
                    new SDKResponse(
                        code: Response::STATUS_CODE_NOCONTENT,
                        model: Response::MODEL_NONE,
                    )
                ],
                contentType: ContentType::NONE
            ))
            ->param('bucketId', '', new UID(), 'Bucket unique ID.')
            ->param('force', false, new Boolean(), 'Force deletion even if there are functions subscribed to events from this bucket.', true)
            ->inject('response')
            ->inject('dbForProject')
            ->inject('queueForDeletes')
            ->inject('queueForEvents')
            ->inject('project')
            ->callback($this->action(...));
    }

    public function action(
        string $bucketId,
        bool $force,
        Response $response,
        Database $dbForProject,
        DeleteEvent $queueForDeletes,
        Event $queueForEvents,
        Document $project
    ) {
        $bucket = $dbForProject->getDocument('buckets', $bucketId);

        if ($bucket->isEmpty()) {
            throw new Exception(Exception::STORAGE_BUCKET_NOT_FOUND);
        }

        $dependencyChecker = new DependencyChecker();
        $dependencies = $dependencyChecker->checkBucketDeletionDependencies($bucketId, $dbForProject);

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

        if (!$dbForProject->deleteDocument('buckets', $bucketId)) {
            throw new Exception(Exception::GENERAL_SERVER_ERROR, 'Failed to remove bucket from DB');
        }

        $queueForDeletes
            ->setType(DELETE_TYPE_DOCUMENT)
            ->setDocument($bucket);

        $queueForEvents
            ->setParam('bucketId', $bucket->getId())
            ->setPayload($response->output($bucket, Response::MODEL_BUCKET))
        ;

        $response->noContent();
    }
}
