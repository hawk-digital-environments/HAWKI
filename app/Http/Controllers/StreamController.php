<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\RoomMessageEvent;
use App\Jobs\SendMessage;
use App\Models\Ai\AiModel;
use App\Services\Ai\Agents\Contracts\AgentInterface;
use App\Services\Ai\AiService;
use App\Services\Ai\Exceptions\AmbiguousModelIdException;
use App\Services\Ai\Exceptions\ErrorCodeExceptionInterface;
use App\Services\Ai\Models\Identifiers\ModelFinder;
use App\Services\Ai\UsageAnalyzerService;
use App\Services\Ai\Extensions\HawkiExtensionsRegistry;
use App\Services\Ai\Values\ClientErrorCode;
use App\Services\Chat\Events\RoomAiWritingEndedEvent;
use App\Services\Chat\Events\RoomAiWritingStartedEvent;
use App\Services\Chat\Message\Handlers\GroupMessageHandler;
use App\Services\Chat\Room\Repositories\RoomRepository;
use App\Services\ExternalContent\CitationUrlCleaner;
use App\Services\Storage\AvatarStorageService;
use App\Services\Users\Repositories\UserRepository;
use Hawk\HawkiCrypto\SymmetricCrypto;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\Data\Citation as CitationData;
use Laravel\Ai\Streaming\Events\Citation;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Laravel\Ai\Streaming\Events\ToolResult;
use Psr\Log\LoggerInterface;

class StreamController extends Controller
{
    public function __construct(
        private readonly UsageAnalyzerService $usageAnalyzer,
        private readonly AiService $aiService,
        private readonly AvatarStorageService $avatarStorage,
        private readonly GroupMessageHandler $groupMessageHandler,
        private readonly LoggerInterface $logger,
        private readonly UserRepository $userRepository,
        private readonly RoomRepository $roomRepository,
        private readonly CitationUrlCleaner $citationCleaner,
        private readonly HawkiExtensionsRegistry $hawkiExtensions,
        private readonly ModelFinder $modelFinder,
    ) {
    }

    public function handleExternalRequest(Request $request)
    {
        // Find out user model
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        try {
            // Validate request data
            $validatedData = $request->validate([
                'payload.model' => 'required|string',
                'payload.messages' => 'required|array',
                'payload.messages.*.role' => 'required|string',
                'payload.messages.*.content' => 'required|array',
                'payload.messages.*.content.text' => 'required|string',
                'payload.tools' => 'sometimes|array',
                'payload.tools.*' => 'string',
            ]);
        } catch (ValidationException $e) {
            // Return detailed validation error response
            return response()->json([
                'success' => false,
                'message' => 'Validation Error',
                'errors' => $e->errors(),
            ], 422);
        }

        // External apps may still send a plain model id, everything after this point only knows the
        // qualified one. A plain id offered by several providers is rejected: the client must use
        // the provider-qualified format (or the numeric id).
        try {
            $model = $this->modelFinder->findAllowingPlainModelId($validatedData['payload']['model']);
        } catch (AmbiguousModelIdException) {
            return response()->json([
                'success' => false,
                'message' => sprintf(
                    'Duplicate model_id "%s" found. Update the client to use the provider/model format.',
                    $validatedData['payload']['model']
                ),
            ], 400);
        }
        if (!$model) {
            return response()->json([
                'success' => false,
                'message' => 'The requested model is not available.',
            ], 400);
        }

        $validatedData['payload']['model'] = $model->getIdentifier();

        // Handle standard response
        $agent = $this->aiService->getAgent($validatedData);
        $response = $agent->send();

        // Record usage
        $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'api');

        // Return response to client
        return response()->json([
            'success' => true,
            'content' => $response->text,
        ]);
    }

    /**
     * Handle AI connection requests using the new architecture.
     */
    public function handleAiConnectionRequest(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'payload.model' => 'required|string',
                'payload.stream' => 'required|boolean',
                'payload.messages' => 'required|array',
                'payload.messages.*.role' => 'required|string',
                'payload.messages.*.content' => 'required|array',
                'payload.messages.*.content.text' => 'nullable|string',
                'payload.messages.*.content.attachments' => 'nullable|array',
                'payload.tools' => 'nullable|array',
                'payload.tools.*' => 'string',
                'payload.params' => 'nullable|array',
                // Slices declare their own `hawkiExtensions` fields (rules
                // per envelope location); the core merges them without
                // naming any of them.
                ...$this->hawkiExtensions->rulesFor(
                    'payload.hawkiExtensions',
                    'payload.messages.*.hawkiExtensions',
                ),
                'broadcast' => 'required|boolean',
                'isUpdate' => 'nullable|boolean',
                'messageId' => 'nullable|string',
                'threadIndex' => 'nullable|int',
                'slug' => 'nullable|string',
                'key' => 'nullable|string',
            ]);

            // Ensure that nullable fields are set to default values if not provided
            foreach ($validatedData['payload']['messages'] as &$message) {
                if (isset($message['content']['text']) && !\is_string($message['content']['text'])) {
                    $message['content']['text'] = '';
                }

                if (isset($message['content']['attachments']) && !\is_array($message['content']['attachments'])) {
                    $message['content']['attachments'] = [];
                }
            }

            unset($message);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation Error',
                'errors' => $e->errors(),
            ], 422);
        }

        // Materialize selections before opening a stream or acknowledging background work.
        // The context captures the initiating user here and reloads that ID at every execution.
        $validatedData['payload']['broadcast'] = $validatedData['broadcast'];
        $agent = $this->aiService->getAgent($validatedData);

        if ($validatedData['broadcast']) {
            $room = $this->roomRepository->findOneBySlugOrFail($validatedData['slug']);

            try {
                $model = $this->modelFinder->findOrFail($validatedData['payload']['model']);
            } catch (\Throwable) {
                return response()->json(['error' => 'The requested model is not available.'], 400);
            }

            RoomAiWritingStartedEvent::dispatch($room, $model);

            // Broadcast initial generation status immediately
            broadcast(new RoomMessageEvent([
                'type' => 'status',
                'data' => [
                    'slug' => $room->slug,
                    'isGenerating' => true,
                    'model' => $validatedData['payload']['model'],
                ],
            ]));

            // We want the request to be handled after the response is sent,
            // so we register a shutdown function to handle the group chat request
            // This allows the client to receive a response immediately while processing continues in the background
            // This is useful for group chat requests where we don't want to block the client waiting for the AI response
            // and we want to handle the request asynchronously.
            // Note: This is not the best practice and should be migrated into a proper job queue in the future.
            register_shutdown_function(function () use ($validatedData, $model, $agent): void {
                $this->handleGroupChatRequest($validatedData, $model, $agent);
            });

            return response()->json(['success' => true]);
        }

        if (false === $validatedData['payload']['stream']) {
            return response()->json($this->handleNonStreamingRequest($validatedData, $agent));
        }

        try {
            return response()->stream(
                callback: fn () => yield from $this->handleStreamingRequest($validatedData, $agent),
                headers: [
                    'Content-Type' => 'text/event-stream',
                    'Cache-Control' => 'no-cache',
                    // @todo I deem those two weird in this context, but they are in the original code, so I keep them for now. I will investigate if they are needed.
                    'Connection' => 'keep-alive',
                    'Access-Control-Allow-Origin' => '*',
                ],
            );
        } catch (RequestException $e) {
            $this->logger->error('RequestException while streaming response of agent', [
                'exception' => $e,
                'response' => $e->response->body(),
            ]);

            return response()->json(['success' => false], 500);
        } catch (\Throwable $e) {
            $this->logger->error('Unexpected error while streaming response of agent', ['exception' => $e]);

            return response()->json(['success' => false], 500);
        }
    }

    /**
     * Handle streaming request with the new architecture.
     */
    private function handleStreamingRequest(
        array $validatedData,
        AgentInterface $agent,
    ): iterable {
        $hawki = $this->userRepository->findHawki();
        $avatar_url = $this->avatarStorage->retrieveAvatar($hawki)?->getUrl();

        // Every error packet carries a code (`ClientErrorCode`); `content` stays for clients that do not know it.
        $formatError = static fn(string $errorMessage, ClientErrorCode $code = ClientErrorCode::GenerationFailed) => json_encode([
                'content' => $errorMessage,
                'code' => $code->value,
                'type' => 'error',
                'isDone' => true,
            ], JSON_THROW_ON_ERROR) . "\n";

        $formatData = function (
            array|object|string $content,
            string $type,
            bool $isDone = false,
            ?array $status = null,
            ?array $additionalData = null,
        ) use ($formatError) {
            $messageData = array_merge(
                $additionalData ?? [],
                [
                    'isDone' => $isDone,
                    'content' => $content,
                    'type' => $type,
                    'status' => $status,
                ],
            );

            try {
                return json_encode($messageData, \JSON_THROW_ON_ERROR) . "\n";
            } catch (\Throwable $e) {
                $this->logger->error('Error encoding message data to JSON', [
                    'exception' => $e,
                    'messageData' => array_merge(
                        $messageData,
                        ['author' => '**hidden**', 'content' => '**hidden**'],
                    ),
                ]);

                return $formatError('There was an HAWKI internal issue. Please try again later.');
            }
        };

        yield $formatData(
            content: '',
            type: 'header',
            isDone: false,
            status: null,
            additionalData: [
                'author' => [
                    'username' => $hawki->username,
                    'name' => $hawki->name,
                    'avatar_url' => $avatar_url,
                ],
                'model' => $validatedData['payload']['model'] ?? 'unknown',
                'tools' => $validatedData['payload']['tools'] ?? [],
            ],
        );

        try {
            $res = $agent->sendStreaming();

            // We batch the citations first, so we can clean them all at once
            // We do this, because we can do multiple URL requests in parallel, which is faster than doing them one by one
            /** @var list<CitationData> $citations */
            $citations = [];

            foreach ($res as $chunk) {
                switch (true) {
                    case $chunk instanceof Error:
                        $this->logger->error('Error chunk received from agent response', ['chunk' => $chunk]);

                        yield $formatData(content: $chunk->message, type: 'message', isDone: true);

                        break;

                    case $chunk instanceof Citation:
                        $citations[] = $chunk->citation;

                        break;

                    case $chunk instanceof TextDelta:
                        yield $formatData(content: $chunk->delta, type: 'message');

                        break;

                    case $chunk instanceof ReasoningStart:
                        yield $formatData(content: $chunk->toArray(), type: 'reasoning_start');

                        break;

                    case $chunk instanceof ReasoningDelta:
                        yield $formatData(content: $chunk->toArray(), type: 'reasoning_delta');

                        break;

                    case $chunk instanceof ReasoningEnd:
                        yield $formatData(content: $chunk->toArray(), type: 'reasoning_end');

                        break;

                    case $chunk instanceof ProviderToolEvent:
                        yield $formatData(content: $chunk->toArray(), type: 'provider_tool_event');

                        break;

                    case $chunk instanceof ToolCallEvent:
                        yield $formatData(content: $chunk->toArray(), type: 'tool_call');

                        break;

                    case $chunk instanceof ToolResult:
                        yield $formatData(content: $chunk->toArray(), type: 'tool_result');

                        break;

                    case $chunk instanceof StreamEnd:
                        foreach ($this->citationCleaner->cleanMany($citations) as $cleanedCitation) {
                            yield $formatData(content: $cleanedCitation, type: 'citation');
                        }

                        yield $formatData(content: '', type: 'message');

                        break;
                }
            }

            // Token usage is only known once the stream is fully consumed. It rides
            // along on the completion packet so clients can show per-response metrics.
            yield $formatData(
                content: $res->text,
                type: 'completion',
                isDone: true,
                additionalData: ['usage' => $agent->getUsage()->toArray()],
            );
        } catch (RequestException $e) {
            $this->logger->error('RequestException while streaming response of agent', [
                'exception' => $e,
                'response' => $e->response->body(),
            ]);
            $code = ClientErrorCode::fromThrowable($e);
            yield $formatError($code->fallbackMessage(), $code);
            return;
        } catch (ErrorCodeExceptionInterface $e) {
            // The stream has already started, so the exception's 422 cannot be sent; its code travels in the error packet.
            $this->logger->warning('Error-code exception aborted the streamed agent run', ['exception' => $e]);
            $code = $e->errorCode();
            yield $formatError($code->fallbackMessage(), $code);
            return;
        } catch (\Throwable $e) {
            $this->logger->error('Something went wrong in the stream', ['exception' => $e]);
            $code = ClientErrorCode::fromThrowable($e);
            yield $formatError($code->fallbackMessage(), $code);
            return;
        }

        $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'private');
    }

    /**
     * Handle a non-streaming request that is not part of a group chat.
     * This is used for the "export" feature, or any other feature that requires a single response from the AI agent without streaming.
     */
    private function handleNonStreamingRequest(array $validatedData, AgentInterface $agent): array
    {
        try {
            $res = $agent->send();
        } catch (RequestException $e) {
            $this->logger->error('RequestException while sending request to agent', [
                'exception' => $e,
                'response' => $e->response->body(),
            ]);

            return ['success' => false, 'error' => 'There was an error while sending your request to the AI agent. Please try again later.'];
        } catch (\Throwable $e) {
            $this->logger->error('Unexpected error while sending request to agent', ['exception' => $e]);

            return ['success' => false, 'error' => 'There was an unexpected error while processing your request. Please try again later.'];
        }

        // Record usage
        // The "private" here is crap. Because this may not be a private request, but for example a group chat export.
        // However, I would have to pass a lot of additional data to resolve this properly.
        // For now this is fine and in the future we should generally clean up the token tracking.
        $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'private');

        try {
            $content = ['text' => $res->text];

            // Provider and RAG document citations ride the same encrypted
            // content shape as the streaming paths.
            $citations = $res->meta->citations->all();

            if ([] !== $citations) {
                $content['citations'] = $citations;
            }

            return ['success' => true, 'content' => json_encode($content, \JSON_THROW_ON_ERROR)];
        } catch (\Throwable $e) {
            $this->logger->error('Error encoding message data to JSON', [
                'exception' => $e,
            ]);

            return ['success' => false, 'error' => 'There was an error while processing the AI agent response. Please try again later.'];
        }
    }

    /**
     * Handle group chat requests with the new architecture.
     */
    private function handleGroupChatRequest(array $validatedData, AiModel $model, AgentInterface $agent): void
    {
        $isUpdate = (bool) ($validatedData['isUpdate'] ?? false);
        // Store the qualified identifier, even if the request referenced the model by its numeric id
        $validatedData['payload']['model'] = $model->getIdentifier();

        $room = $this->roomRepository->findOneBySlugOrFail($validatedData['slug']);

        try {
            // Broadcast initial generation status
            $generationStatus = [
                'type' => 'status',
                'data' => [
                    'slug' => $room->slug,
                    'isGenerating' => true,
                    'model' => $validatedData['payload']['model'],
                ],
            ];

            broadcast(new RoomMessageEvent($generationStatus));

            // We set this to true, to tell the request factory to look for the group chat context and not the private context.
            // Ugly as sin, and a real hack, but just a temporary construct until 2.6.0, so go and judge me!
            $validatedData['payload']['broadcast'] = true;

            $res = $agent->send();

            $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'group');

            $text = $res->text;

            $citations = $this->citationCleaner->cleanMany($res->meta->citations->all());
        } catch (\Throwable $e) {
            $this->logger->error('Error handling group chat request', [
                'exception' => $e,
                'room_slug' => $room->slug,
            ]);

            broadcast(new RoomMessageEvent([
                'type' => 'status',
                'data' => [
                    'slug' => $room->slug,
                    'isGenerating' => false,
                    'error' => 'Failed to generate response. Please try again later.',
                    'code' => null,
                    'model' => $validatedData['payload']['model'],
                ],
            ]));

            return;
        }

        $content = [
            'text' => $text,
        ];

        if (!empty($citations)) {
            $content['citations'] = array_map(static function (CitationData $citation): array {
                if ($citation instanceof Arrayable) {
                    return $citation->toArray();
                }

                return [
                    'title' => $citation->title ?? '',
                ];
            }, $citations);
        }

        $encryptedData = (new SymmetricCrypto())->encrypt(
            json_encode($content, \JSON_THROW_ON_ERROR),
            base64_decode($validatedData['key'], true),
        );

        // Store message
        $member = $room->members()->where('user_id', 1)->firstOrFail();

        if ($isUpdate) {
            $message = $this->groupMessageHandler->update($room, [
                'message_id' => $validatedData['messageId'],
                'model' => $validatedData['payload']['model'],
                'content' => [
                    'text' => [
                        'ciphertext' => base64_encode($encryptedData->ciphertext),
                        'iv' => base64_encode($encryptedData->iv),
                        'tag' => base64_encode($encryptedData->tag),
                    ],
                ],
                'metadata' => [
                    'tools' => $validatedData['payload']['tools'] ?? null,
                    'params' => $validatedData['payload']['params'] ?? null,
                ],
            ]);
        } else {
            $message = $this->groupMessageHandler->create(
                $room,
                [
                    'threadId' => $validatedData['threadIndex'],
                    'member' => $member,
                    'message_role' => 'assistant',
                    'model' => $validatedData['payload']['model'],
                    'content' => [
                        'text' => [
                            'ciphertext' => base64_encode($encryptedData->ciphertext),
                            'iv' => base64_encode($encryptedData->iv),
                            'tag' => base64_encode($encryptedData->tag),
                        ],
                    ],
                    'metadata' => [
                        'tools' => $validatedData['payload']['tools'] ?? null,
                        'params' => $validatedData['payload']['params'] ?? null,
                    ],
                ],
                $member->user,
            );
        }

        $broadcastObject = [
            'slug' => $room->slug,
            'message_id' => $message->message_id,
        ];

        SendMessage::dispatch($broadcastObject, $isUpdate)->onQueue('message_broadcast');

        RoomAiWritingEndedEvent::dispatch($room, $model);

        // Update and broadcast final generation status
        broadcast(new RoomMessageEvent([
            'type' => 'status',
            'data' => [
                'slug' => $room->slug,
                'isGenerating' => false,
                'model' => $validatedData['payload']['model'],
            ],
        ]));
    }
}
