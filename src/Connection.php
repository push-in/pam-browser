<?php

declare(strict_types=1);

namespace Pam\Browser;

use JsonException;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Protocol\Command;
use Pam\Browser\Protocol\Event;
use Pam\Browser\Protocol\Response;
use Pam\Browser\Transport\Transport;

final class Connection
{
    /** Default memory budget of the event queue that waitForEvent() reads. */
    public const int DEFAULT_MAX_QUEUED_EVENT_BYTES = 8_388_608;

    private const MAX_QUEUED_EVENTS_PER_METHOD = 256;
    private const MAX_PENDING_RESPONSES = 256;

    private int $nextCommandId = 1;

    /** @var array<string, list<callable(Event): void>> */
    private array $listeners = [];

    /**
     * Events kept for waitForEvent(), oldest first, with their memory cost
     * and arrival order.
     *
     * @var array<string, list<array{Event, int, int}>>
     */
    private array $eventQueue = [];

    private int $queuedEventBytes = 0;
    private int $eventSequence = 0;

    /** @var array<int, string> */
    private array $pendingResponses = [];

    /**
     * @param int $maxQueuedEventBytes memory the event queue may hold for
     *        waitForEvent(), counted as the decoded size of each event. When
     *        it is full the oldest events go first; an event larger than the
     *        whole budget still reaches the listeners but is not queued. 0
     *        disables the queue for connections that only use listeners.
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly int $maxQueuedEventBytes = self::DEFAULT_MAX_QUEUED_EVENT_BYTES,
    ) {
        if ($maxQueuedEventBytes < 0) {
            throw new ProtocolException('The event queue budget cannot be negative.');
        }
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    public function command(
        string $method,
        array $parameters = [],
        ?string $sessionId = null,
        float $timeoutSeconds = 30.0,
    ): array {
        $command = new Command($this->nextCommandId++, $method, $parameters, $sessionId);
        $this->transport->send($command->toJson());
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $pending = $this->pendingResponses[$command->id] ?? null;
            if ($pending !== null) {
                unset($this->pendingResponses[$command->id]);

                return Response::fromPayload($pending)->result;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }

            try {
                $payload = $this->transport->receive($remaining);
            } catch (MessageTooLarge $dropped) {
                if ($dropped->commandId() === $command->id) {
                    throw $dropped;
                }
                continue;
            }
            if ($payload === null) {
                break;
            }

            $messageId = $this->messageId($payload);
            if ($messageId === null) {
                $this->dispatchEvent($payload);
                continue;
            }

            if ($messageId !== $command->id) {
                $this->queueResponse($messageId, $payload);
                continue;
            }

            return Response::fromPayload($payload)->result;
        } while (true);

        throw new ProtocolException(sprintf(
            'Timed out waiting for CDP command %d (%s).',
            $command->id,
            $command->method,
        ));
    }

    /** @param callable(Event): void $listener */
    public function on(string $method, callable $listener): void
    {
        $this->listeners[$method][] = $listener;
    }

    /**
     * Reads one message and dispatches it. Returns false on timeout; a
     * message dropped for exceeding the transport's byte limit counts as
     * read and reaches no listener.
     */
    public function pump(float $timeoutSeconds = 0.0): bool
    {
        try {
            $payload = $this->transport->receive($timeoutSeconds);
        } catch (MessageTooLarge) {
            return true;
        }
        if ($payload === null) {
            return false;
        }

        $messageId = $this->messageId($payload);
        if ($messageId !== null) {
            $this->queueResponse($messageId, $payload);

            return true;
        }

        $this->dispatchEvent($payload);

        return true;
    }

    /** @param null|callable(Event): bool $predicate */
    public function waitForEvent(
        string $method,
        ?callable $predicate = null,
        float $timeoutSeconds = 30.0,
    ): Event {
        if ($method === '' || $timeoutSeconds <= 0.0) {
            throw new ProtocolException('An event method and positive timeout are required.');
        }

        $deadline = microtime(true) + $timeoutSeconds;
        do {
            foreach ($this->eventQueue[$method] ?? [] as $index => [$event]) {
                if ($predicate === null || $predicate($event)) {
                    $this->unqueueEvent($method, $index);

                    return $event;
                }
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0 || !$this->pump($remaining)) {
                break;
            }
        } while (true);

        throw new ProtocolException(sprintf('Timed out waiting for CDP event %s.', $method));
    }

    public function close(): void
    {
        $this->transport->close();
    }

    private function messageId(string $payload): ?int
    {
        try {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ProtocolException('Received malformed JSON from CDP.', previous: $exception);
        }

        if (!is_array($decoded)) {
            throw new ProtocolException('A CDP message must be a JSON object.');
        }

        return isset($decoded['id']) && is_int($decoded['id']) ? $decoded['id'] : null;
    }

    private function dispatchEvent(string $payload): void
    {
        $memoryBefore = memory_get_usage();
        try {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ProtocolException('Received malformed JSON from CDP.', previous: $exception);
        }
        // What the event will hold in memory: many small values decode to
        // several times their JSON size, so the payload length is a floor.
        $eventBytes = max(strlen($payload), memory_get_usage() - $memoryBefore);

        if (!is_array($decoded) || !isset($decoded['method']) || !is_string($decoded['method'])) {
            throw new ProtocolException('The CDP event does not contain a method.');
        }

        $rawParameters = $decoded['params'] ?? [];
        if (!is_array($rawParameters)) {
            throw new ProtocolException('The CDP event parameters must be an object.');
        }
        $parameters = $this->stringKeyed($rawParameters, 'CDP event parameters');

        $sessionId = $decoded['sessionId'] ?? null;
        $event = new Event(
            $decoded['method'],
            $parameters,
            is_string($sessionId) ? $sessionId : null,
        );

        $this->queueEvent($event, $eventBytes);

        foreach ($this->listeners[$event->method] ?? [] as $listener) {
            $listener($event);
        }
    }

    private function queueEvent(Event $event, int $bytes): void
    {
        if ($bytes > $this->maxQueuedEventBytes) {
            return;
        }

        $this->eventQueue[$event->method][] = [$event, $bytes, $this->eventSequence++];
        $this->queuedEventBytes += $bytes;
        if (count($this->eventQueue[$event->method]) > self::MAX_QUEUED_EVENTS_PER_METHOD) {
            $this->unqueueEvent($event->method, 0);
        }

        while ($this->queuedEventBytes > $this->maxQueuedEventBytes) {
            $oldestMethod = null;
            $oldestSequence = PHP_INT_MAX;
            foreach ($this->eventQueue as $method => $events) {
                if ($events[0][2] < $oldestSequence) {
                    $oldestSequence = $events[0][2];
                    $oldestMethod = (string) $method; // PHP turns a numeric method name into an int key
                }
            }
            if ($oldestMethod === null) {
                break;
            }
            $this->unqueueEvent($oldestMethod, 0);
        }
    }

    private function unqueueEvent(string $method, int $index): void
    {
        $this->queuedEventBytes -= $this->eventQueue[$method][$index][1];
        array_splice($this->eventQueue[$method], $index, 1);
        if ($this->eventQueue[$method] === []) {
            unset($this->eventQueue[$method]);
        }
    }

    private function queueResponse(int $messageId, string $payload): void
    {
        $this->pendingResponses[$messageId] = $payload;
        if (count($this->pendingResponses) > self::MAX_PENDING_RESPONSES) {
            array_shift($this->pendingResponses);
        }
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, mixed>
     */
    private function stringKeyed(array $values, string $label): array
    {
        $normalized = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new ProtocolException($label.' must be a JSON object.');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
