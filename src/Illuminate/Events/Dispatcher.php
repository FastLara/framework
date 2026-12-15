<?php

namespace Illuminate\Events;

use Closure;
use Exception;
use Illuminate\Bus\DebounceLock;
use Illuminate\Bus\UniqueLock;
use Illuminate\Container\Container;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\Attributes\DebounceFor;
use Illuminate\Queue\Attributes\Delay;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue as QueueAttribute;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\Events\UniqueJobSkipped;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Queue\Concerns\ResolvesQueueRoutes;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Support\Traits\ReadsClassAttributes;
use Illuminate\Support\Traits\ReflectsClosures;
use LogicException;
use ReflectionClass;
use Throwable;

use function call_user_func;
use function count;
use function func_get_args;
use function Illuminate\Support\enum_value;
use function in_array;
use function is_array;
use function is_null;
use function is_object;
use function is_string;

class Dispatcher implements DispatcherContract
{
    use Macroable, ReadsClassAttributes, ReflectsClosures, ResolvesQueueRoutes;

    /**
     * The IoC container instance.
     *
     * @var \Illuminate\Contracts\Container\Container
     */
    protected $container;

    /**
     * The registered event listeners.
     *
     * @var array<string, callable|array|class-string|null>
     */
    protected $listeners = [];

    /**
     * Resolved registration order for loaded events without wildcard listeners.
     *
     * @var array<string, array>
     */
    private array $directListenerPlans = [];

    /**
     * The wildcard listeners.
     *
     * @var array<string, \Closure|string>
     */
    protected $wildcards = [];

    /**
     * The cached wildcard listeners.
     *
     * @var array<string, \Closure|string>
     */
    protected $wildcardsCache = [];

    /**
     * The queue resolver instance.
     *
     * @var callable(): \Illuminate\Contracts\Queue\Queue
     */
    protected $queueResolver;

    /**
     * The database transaction manager resolver instance.
     *
     * @var callable
     */
    protected $transactionManagerResolver;

    /**
     * The currently deferred events.
     *
     * @var array
     */
    protected $deferredEvents = [];

    /**
     * Indicates if events should be deferred.
     *
     * @var bool
     */
    protected $deferringEvents = false;

    /**
     * The specific events to defer (null means defer all events).
     *
     * @var string[]|null
     */
    protected $eventsToDefer = null;

    /**
     * Create a new event dispatcher instance.
     */
    public function __construct(?ContainerContract $container = null)
    {
        $this->container = $container ?: new Container;
    }

    /**
     * Register an event listener with the dispatcher.
     *
     * @param  \Illuminate\Events\QueuedClosure|callable|array|class-string|string  $events
     * @param  \Illuminate\Events\QueuedClosure|callable|array|class-string|null  $listener
     * @return void
     */
    public function listen($events, $listener = null)
    {
        if ($events instanceof Closure) {
            return (new Collection($this->firstClosureParameterTypes($events)))
                ->each(function ($event) use ($events): void {
                    $this->listen($event, $events);
                });
        } elseif ($events instanceof QueuedClosure) {
            return (new Collection($this->firstClosureParameterTypes($events->closure)))
                ->each(function ($event) use ($events): void {
                    $this->listen($event, $events->resolve());
                });
        } elseif ($listener instanceof QueuedClosure) {
            $listener = $listener->resolve();
        }

        $this->directListenerPlans = [];

        foreach ((array) $events as $event) {
            if (str_contains($event, '*')) {
                $this->setupWildcardListen($event, $listener);
            } else {
                $this->listeners[$event][] = $listener;
            }
        }
    }

    /**
     * Setup a wildcard listener callback.
     *
     * @param  string  $event
     * @param  \Closure|string  $listener
     * @return void
     */
    protected function setupWildcardListen($event, $listener)
    {
        $this->wildcards[$event][] = $listener;

        $this->wildcardsCache = [];
    }

    /**
     * Determine if a given event has listeners.
     *
     * @param  string  $eventName
     * @return bool
     */
    public function hasListeners($eventName)
    {
        return isset($this->listeners[$eventName]) ||
               isset($this->wildcards[$eventName]) ||
               (($this->wildcards !== [] || $this::class !== self::class) && $this->hasWildcardListeners($eventName));
    }

    /**
     * Determine whether an ordinary named, non-broadcast event has no work.
     *
     * @internal
     */
    public function canSkipUnobservedEvent(string $event): bool
    {
        return $this::class === self::class && ! $this->deferringEvents &&
            ! class_exists($event, false) && ! $this->hasListeners($event);
    }

    /**
     * Determine whether a known non-broadcast, non-transactional object event
     * has an empty listener plan, without constructing the event.
     *
     * @internal
     */
    public function canSkipUnobservedObjectEvent(string $event): bool
    {
        return $this::class === self::class && ! $this->deferringEvents && $this->wildcards === [] &&
            ($this->directListenerPlans[$event] ?? null) === [];
    }

    /**
     * Determine if prepared statements can be reused without skipping a statement listener.
     *
     * @internal
     */
    public function canReuseUnobservedStatement(): bool
    {
        return $this::class === self::class && ! $this->deferringEvents &&
            ! $this->hasListeners(\Illuminate\Database\Events\StatementPrepared::class);
    }

    /**
     * Determine if the given event has any wildcard listeners.
     *
     * @param  string  $eventName
     * @return bool
     */
    public function hasWildcardListeners($eventName)
    {
        if ($this->wildcards === []) {
            return false;
        }

        if (isset($this->wildcardsCache[$eventName])) {
            return $this->wildcardsCache[$eventName] !== [];
        }

        foreach ($this->wildcards as $key => $listeners) {
            if (Str::is($key, $eventName)) {
                return true;
            }
        }

        if ($this::class === self::class) {
            if (count($this->wildcardsCache) >= 1024) {
                $this->wildcardsCache = [];
            }

            $this->wildcardsCache[$eventName] = [];
        }

        return false;
    }

    /**
     * Register an event and payload to be fired later.
     *
     * @param  string  $event
     * @param  object|array  $payload
     * @return void
     */
    public function push($event, $payload = [])
    {
        $this->listen($event.'_pushed', function () use ($event, $payload): void {
            $this->dispatch($event, $payload);
        });
    }

    /**
     * Flush a set of pushed events.
     *
     * @param  string  $event
     * @return void
     */
    public function flush($event)
    {
        $this->dispatch($event.'_pushed');
    }

    /**
     * Register an event subscriber with the dispatcher.
     *
     * @param  object|string  $subscriber
     * @return void
     */
    public function subscribe($subscriber)
    {
        $subscriber = $this->resolveSubscriber($subscriber);

        $events = $subscriber->subscribe($this);

        if (is_array($events)) {
            foreach ($events as $event => $listeners) {
                foreach (Arr::wrap($listeners) as $listener) {
                    if (is_string($listener) && method_exists($subscriber, $listener)) {
                        $this->listen($event, [$subscriber::class, $listener]);

                        continue;
                    }

                    $this->listen($event, $listener);
                }
            }
        }
    }

    /**
     * Resolve the subscriber instance.
     *
     * @param  object|class-string  $subscriber
     * @return ($subscriber is object ? object : mixed)
     */
    protected function resolveSubscriber($subscriber)
    {
        if (is_string($subscriber)) {
            return $this->container->make($subscriber);
        }

        return $subscriber;
    }

    /**
     * Fire an event until the first non-null response is returned.
     *
     * @param  string|object  $event
     * @param  mixed  $payload
     * @return array|null
     */
    public function until($event, $payload = [])
    {
        return $this->dispatch($event, $payload, true);
    }

    /**
     * Fire an event and call the listeners.
     *
     * @param  string|object  $event
     * @param  mixed  $payload
     * @param  bool  $halt
     * @return array|null
     */
    public function dispatch($event, $payload = [], $halt = false)
    {
        // When the given "event" is actually an object, we will assume it is an event
        // object, and use the class as the event name and this event itself as the
        // payload to the handler, which makes object-based events quite simple.
        if ($this::class === self::class) {
            if (is_object($event)) {
                $isEventObject = true;
                $parsedEvent = $event::class;

                if (! $this->deferringEvents && $this->wildcards === [] &&
                    ($this->directListenerPlans[$parsedEvent] ?? null) === [] &&
                    ! $event instanceof ShouldBroadcast && ! $event instanceof ShouldDispatchAfterCommit) {
                    return $halt ? null : [];
                }

                $parsedPayload = [$event];
            } elseif (is_string($event)) {
                if (! $this->deferringEvents && $this->wildcards === [] &&
                    (($this->directListenerPlans[$event] ?? null) === [] || (! isset($this->listeners[$event]) && ! class_exists($event, false))) &&
                    ($payload === [] || (! ($payload instanceof ShouldBroadcast) && (! is_array($payload) || ! ($payload[0] ?? null) instanceof ShouldBroadcast)))) {
                    return $halt ? null : [];
                }

                $isEventObject = false;
                $parsedEvent = $event;
                $parsedPayload = is_array($payload) ? $payload : Arr::wrap($payload);
            } else {
                [$isEventObject, $parsedEvent, $parsedPayload] = [
                    false,
                    ...$this->parseEventAndPayload($event, $payload),
                ];
            }
        } else {
            [$isEventObject, $parsedEvent, $parsedPayload] = [
                is_object($event),
                ...$this->parseEventAndPayload($event, $payload),
            ];
        }

        if ($this->shouldDeferEvent($parsedEvent)) {
            $this->deferredEvents[] = func_get_args();

            return null;
        }

        // If the event is not intended to be dispatched unless the current database
        // transaction is successful, we'll register a callback which will handle
        // dispatching this event on the next successful DB transaction commit.
        if ($isEventObject &&
            $parsedPayload[0] instanceof ShouldDispatchAfterCommit &&
            ! is_null($transactions = $this->resolveTransactionManager())) {
            $transactions->addCallback(
                fn () => $this->invokeListeners($parsedEvent, $parsedPayload, $halt)
            );

            return null;
        }

        return $this->invokeListeners($parsedEvent, $parsedPayload, $halt);
    }

    /**
     * Broadcast an event and call its listeners.
     *
     * @param  string|object  $event
     * @param  mixed  $payload
     * @param  bool  $halt
     * @return array|null
     */
    protected function invokeListeners($event, $payload, $halt = false)
    {
        if ($this->shouldBroadcast($payload)) {
            $this->broadcastEvent($payload[0]);
        }

        $responses = [];

        // Ordinary and interface listeners can be invoked directly. Keep the
        // prepared-listener path for wildcard listeners and custom dispatchers.
        $direct = $this::class === self::class && is_string($event) &&
            $this->wildcards === [];

        $listeners = $direct
            ? ($this->directListenerPlans[$event] ?? $this->compileDirectListeners($event))
            : $this->getListeners($event);

        $directArgs = $direct
            ? (array_is_list($payload) ? $payload : array_values($payload))
            : null;

        foreach ($listeners as $listener) {
            if ($direct) {
                if (is_string($listener) || (is_array($listener) && isset($listener[0]) && is_string($listener[0]))) {
                    $listener = $this->createClassCallable($listener);
                }

                $response = $listener(...$directArgs);
            } else {
                $response = $listener($event, $payload);
            }

            // If a response is returned from the listener and event halting is enabled
            // we will just return this response, and not call the rest of the event
            // listeners. Otherwise we will add the response on the response list.
            if ($halt && ! is_null($response)) {
                return $response;
            }

            // If a boolean false is returned from a listener, we will stop propagating
            // the event to any further listeners down in the chain, else we keep on
            // looping through the listeners and firing every one in our sequence.
            if ($response === false) {
                break;
            }

            $responses[] = $response;
        }

        return $halt ? null : $responses;
    }

    /**
     * Cache listener registrations, never resolved listener instances or results.
     */
    private function compileDirectListeners(string $event): array
    {
        $listeners = $this->listeners[$event] ?? [];

        if (! class_exists($event, false)) {
            return $listeners;
        }

        foreach (class_implements($event) as $interface) {
            if (isset($this->listeners[$interface])) {
                $listeners = array_merge($listeners, $this->listeners[$interface]);
            }
        }

        if (count($this->directListenerPlans) < 256) {
            $this->directListenerPlans[$event] = $listeners;
        }

        return $listeners;
    }

    /**
     * Parse the given event and payload and prepare them for dispatching.
     *
     * @param  mixed  $event
     * @param  mixed  $payload
     * @return array{string, array}
     */
    protected function parseEventAndPayload($event, $payload)
    {
        if (is_object($event)) {
            [$payload, $event] = [[$event], $event::class];
        }

        return [$event, Arr::wrap($payload)];
    }

    /**
     * Determine if the payload has a broadcastable event.
     *
     * @return bool
     */
    protected function shouldBroadcast(array $payload)
    {
        return isset($payload[0]) &&
               $payload[0] instanceof ShouldBroadcast &&
               $this->broadcastWhen($payload[0]);
    }

    /**
     * Check if the event should be broadcasted by the condition.
     *
     * @param  mixed  $event
     * @return bool
     */
    protected function broadcastWhen($event)
    {
        return method_exists($event, 'broadcastWhen')
            ? $event->broadcastWhen()
            : true;
    }

    /**
     * Broadcast the given event class.
     *
     * @param  \Illuminate\Contracts\Broadcasting\ShouldBroadcast  $event
     * @return void
     */
    protected function broadcastEvent($event)
    {
        $this->container->make(BroadcastFactory::class)->queue($event);
    }

    /**
     * Get all of the listeners for a given event name.
     *
     * @param  string  $eventName
     * @return array
     */
    public function getListeners($eventName)
    {
        if ($this::class === self::class) {
            if (! isset($this->listeners[$eventName])) {
                $listeners = $this->wildcards === []
                    ? []
                    : ($this->wildcardsCache[$eventName] ?? $this->getWildcardListeners($eventName));
            } elseif ($this->wildcards === []) {
                $listeners = $this->prepareListeners($eventName);
            } else {
                $wildcards = $this->wildcardsCache[$eventName] ?? $this->getWildcardListeners($eventName);

                $listeners = $wildcards === []
                    ? $this->prepareListeners($eventName)
                    : array_merge($this->prepareListeners($eventName), $wildcards);
            }
        } else {
            $listeners = array_merge(
                $this->prepareListeners($eventName),
                $this->wildcardsCache[$eventName] ?? $this->getWildcardListeners($eventName)
            );
        }

        return class_exists($eventName, false)
            ? $this->addInterfaceListeners($eventName, $listeners)
            : $listeners;
    }

    /**
     * Get the wildcard listeners for the event.
     *
     * @param  string  $eventName
     * @return array
     */
    protected function getWildcardListeners($eventName)
    {
        $wildcards = [];

        foreach ($this->wildcards as $key => $listeners) {
            if (Str::is($key, $eventName)) {
                foreach ($listeners as $listener) {
                    $wildcards[] = $this->makeListener($listener, true);
                }
            }
        }

        return $this->wildcardsCache[$eventName] = $wildcards;
    }

    /**
     * Add the listeners for the event's interfaces to the given array.
     *
     * @param  string  $eventName
     * @return array
     */
    protected function addInterfaceListeners($eventName, array $listeners = [])
    {
        foreach (class_implements($eventName) as $interface) {
            if (isset($this->listeners[$interface])) {
                foreach ($this->prepareListeners($interface) as $names) {
                    $listeners = array_merge($listeners, (array) $names);
                }
            }
        }

        return $listeners;
    }

    /**
     * Prepare the listeners for a given event.
     *
     * @return \Closure[]
     */
    protected function prepareListeners(string $eventName)
    {
        $listeners = [];

        foreach ($this->listeners[$eventName] ?? [] as $listener) {
            $listeners[] = $this->makeListener($listener);
        }

        return $listeners;
    }

    /**
     * Register an event listener with the dispatcher.
     *
     * @param  \Closure|string|array{class-string, string}  $listener
     * @param  bool  $wildcard
     * @return \Closure
     */
    public function makeListener($listener, $wildcard = false)
    {
        if (is_string($listener)) {
            return $this->createClassListener($listener, $wildcard);
        }

        if (is_array($listener) && isset($listener[0]) && is_string($listener[0])) {
            return $this->createClassListener($listener, $wildcard);
        }

        return function ($event, $payload) use ($listener, $wildcard) {
            if ($wildcard) {
                return $listener($event, $payload);
            }

            return $listener(...array_values($payload));
        };
    }

    /**
     * Create a class based listener using the IoC container.
     *
     * @param  string  $listener
     * @param  bool  $wildcard
     * @return \Closure
     */
    public function createClassListener($listener, $wildcard = false)
    {
        return function ($event, $payload) use ($listener, $wildcard) {
            if ($wildcard) {
                return call_user_func($this->createClassCallable($listener), $event, $payload);
            }

            $callable = $this->createClassCallable($listener);

            return $callable(...array_values($payload));
        };
    }

    /**
     * Create the class based event callable.
     *
     * @param  array{class-string, string}|string  $listener
     * @return callable
     */
    protected function createClassCallable($listener)
    {
        static $signatures = [];

        $signatureKey = $this::class === self::class
            ? (is_string($listener)
                ? $listener
                : (is_array($listener) && count($listener) === 2 && is_string($listener[0]) && is_string($listener[1])
                    ? $listener[0].'@'.$listener[1]
                    : null))
            : null;

        if ($signatureKey !== null && isset($signatures[$signatureKey])) {
            [$class, $method, $queued] = $signatures[$signatureKey];
        } else {
            [$class, $method] = is_array($listener)
                ? $listener
                : $this->parseClassCallable($listener);

            if (! method_exists($class, $method)) {
                $method = '__invoke';
            }

            $queued = $this->handlerShouldBeQueued($class);

            if ($signatureKey !== null && is_string($class) && class_exists($class, false) && count($signatures) < 1024) {
                $signatures[$signatureKey] = [$class, $method, $queued];
            }
        }

        if ($queued) {
            return $this->createQueuedHandlerCallable($class, $method);
        }

        $listener = $this->container->make($class);

        return $this->handlerShouldBeDispatchedAfterDatabaseTransactions($listener)
                && ! in_array($method, ['creating', 'updating', 'saving', 'deleting', 'restoring', 'forceDeleting'])
            ? $this->createCallbackForListenerRunningAfterCommits($listener, $method)
            : [$listener, $method];
    }

    /**
     * Parse the class listener into class and method.
     *
     * @param  string  $listener
     * @return array{class-string, string}
     */
    protected function parseClassCallable($listener)
    {
        return Str::parseCallback($listener, 'handle');
    }

    /**
     * Determine if the event handler class should be queued.
     *
     * @param  class-string  $class
     * @return bool
     *
     * @phpstan-assert-if-true class-string<\Illuminate\Contracts\Queue\ShouldQueue> $class
     */
    protected function handlerShouldBeQueued($class)
    {
        try {
            return is_a($class, ShouldQueue::class, true);
        } catch (Exception) {
            return false;
        }
    }

    /**
     * Create a callable for putting an event handler on the queue.
     *
     * @param  class-string  $class
     * @param  string  $method
     * @return \Closure(): void
     */
    protected function createQueuedHandlerCallable($class, $method)
    {
        return function () use ($class, $method): void {
            $arguments = array_map(function ($a) {
                return is_object($a) ? clone $a : $a;
            }, func_get_args());

            if ($this->handlerWantsToBeQueued($class, $arguments)) {
                $this->queueHandler($class, $method, $arguments);
            }
        };
    }

    /**
     * Determine if the given event handler should be dispatched after all database transactions have committed.
     *
     * @param  mixed  $listener
     * @return bool
     */
    protected function handlerShouldBeDispatchedAfterDatabaseTransactions($listener)
    {
        return (($listener->afterCommit ?? null) ||
                $listener instanceof ShouldHandleEventsAfterCommit) &&
                $this->resolveTransactionManager();
    }

    /**
     * Create a callable for dispatching a listener after database transactions.
     *
     * @param  mixed  $listener
     * @param  string  $method
     * @return \Closure
     */
    protected function createCallbackForListenerRunningAfterCommits($listener, $method)
    {
        return function () use ($method, $listener): void {
            $payload = func_get_args();

            $this->resolveTransactionManager()->addCallback(
                function () use ($listener, $method, $payload): void {
                    $listener->$method(...$payload);
                }
            );
        };
    }

    /**
     * Determine if the event handler wants to be queued.
     *
     * @param  class-string  $class
     * @param  array  $arguments
     * @return bool
     */
    protected function handlerWantsToBeQueued($class, $arguments)
    {
        $instance = $this->container->make($class);

        if (method_exists($instance, 'shouldQueue')) {
            return $instance->shouldQueue($arguments[0]);
        }

        return true;
    }

    /**
     * Queue the handler class.
     *
     * @param  string  $class
     * @param  string  $method
     * @param  array  $arguments
     * @return void
     *
     * @throws \LogicException
     */
    protected function queueHandler($class, $method, $arguments)
    {
        [$listener, $job] = $this->createListenerAndJob($class, $method, $arguments);

        $debounceFor = $this->getAttributeValue($listener, DebounceFor::class, 'debounceFor');

        if (! is_null($debounceFor) && $job->shouldBeUnique) {
            throw new LogicException('A debounced listener cannot also implement ShouldBeUnique.');
        }

        if ($job->shouldBeUnique &&
            ! (new UniqueLock($this->container->make(Cache::class)))->acquire($job)) {
            $this->dispatch(new UniqueJobSkipped($job));

            return;
        }

        try {
            $connectionName = method_exists($listener, 'viaConnection')
                ? (isset($arguments[0]) ? $listener->viaConnection($arguments[0]) : $listener->viaConnection())
                : $this->getAttributeValue($listener, Connection::class, 'connection');

            $connection = $this->resolveQueue()->connection(
                $connectionName ?? $this->resolveConnectionFromQueueRoute($listener) ?? null
            );

            $queue = method_exists($listener, 'viaQueue')
                ? (isset($arguments[0]) ? $listener->viaQueue($arguments[0]) : $listener->viaQueue())
                : $this->getAttributeValue($listener, QueueAttribute::class, 'queue');

            $delay = method_exists($listener, 'withDelay')
                ? (isset($arguments[0]) ? $listener->withDelay($arguments[0]) : $listener->withDelay())
                : $this->getAttributeValue($listener, Delay::class, 'delay');

            $queue ??= $this->resolveQueueFromQueueRoute($listener) ?? null;

            if (! is_null($debounceFor)) {
                $debounce = (new DebounceLock($this->container->make(Cache::class)))->acquire(
                    $job, $debounceFor, $this->getAttributeInstance($listener, DebounceFor::class)?->maxWait
                );

                $job->debounceOwner = $debounce['owner'];

                $delay ??= $debounce['maxWaitExceeded'] ? 0 : $debounceFor;
            }

            is_null($delay)
                ? $connection->pushOn(enum_value($queue), $job)
                : $connection->laterOn(enum_value($queue), $delay, $job);
        } catch (Throwable $e) {
            if ($job->shouldBeUnique) {
                (new UniqueLock($this->container->make(Cache::class)))->release($job);
            }

            throw $e;
        }
    }

    /**
     * Create the listener and job for a queued listener.
     *
     * @template TListener
     *
     * @param  class-string<TListener>  $class
     * @param  string  $method
     * @param  array  $arguments
     * @return array{TListener, mixed}
     *
     * @throws \ReflectionException
     */
    protected function createListenerAndJob($class, $method, $arguments)
    {
        $listener = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        return [$listener, $this->propagateListenerOptions(
            $listener, new CallQueuedListener($class, $method, $arguments)
        )];
    }

    /**
     * Propagate listener options to the job.
     *
     * @param  mixed  $listener
     * @param  \Illuminate\Events\CallQueuedListener  $job
     * @return \Illuminate\Events\CallQueuedListener
     */
    protected function propagateListenerOptions($listener, $job)
    {
        return tap($job, function ($job) use ($listener): void {
            $data = array_values($job->data);

            if ($listener instanceof ShouldQueueAfterCommit) {
                $job->afterCommit = true;
            } else {
                $job->afterCommit = property_exists($listener, 'afterCommit') ? $listener->afterCommit : null;
            }

            $job->backoff = method_exists($listener, 'backoff') ? $listener->backoff(...$data) : $this->getAttributeValue($listener, Backoff::class, 'backoff');
            $job->maxExceptions = $this->getAttributeValue($listener, MaxExceptions::class, 'maxExceptions');
            $job->retryUntil = match (true) {
                method_exists($listener, 'retryUntil') => $listener->retryUntil(...$data),
                ! is_null($retryFor = $this->getAttributeValue($listener, RetryFor::class)) => Carbon::now()->addSeconds($retryFor),
                default => null,
            };
            $job->shouldBeEncrypted = $listener instanceof ShouldBeEncrypted;
            $job->timeout = $this->getAttributeValue($listener, Timeout::class, 'timeout');
            $job->failOnTimeout = $this->getAttributeValue($listener, FailOnTimeout::class, 'failOnTimeout') ?? false;
            $job->countCrashesAsExceptions = $this->getAttributeValue($listener, CountCrashesAsExceptions::class, 'countCrashesAsExceptions') ?? false;
            $job->deleteWhenMissingModels = $this->getAttributeValue($listener, DeleteWhenMissingModels::class, 'deleteWhenMissingModels') ?? false;
            $job->tries = method_exists($listener, 'tries') ? $listener->tries(...$data) : $this->getAttributeValue($listener, Tries::class, 'tries');
            $job->messageGroup = method_exists($listener, 'messageGroup') ? $listener->messageGroup(...$data) : ($listener->messageGroup ?? null);
            $job->withDeduplicator(method_exists($listener, 'deduplicator')
                ? $listener->deduplicator(...$data)
                : (method_exists($listener, 'deduplicationId') ? $listener->deduplicationId(...) : null)
            );

            $job->through(array_merge(
                method_exists($listener, 'middleware') ? $listener->middleware(...$data) : [],
                $listener->middleware ?? []
            ));

            $job->shouldBeUnique = $listener instanceof ShouldBeUnique;
            $job->shouldBeUniqueUntilProcessing = $listener instanceof ShouldBeUniqueUntilProcessing;

            if ($job->shouldBeUnique) {
                $job->uniqueId = method_exists($listener, 'uniqueId')
                    ? $listener->uniqueId(...$data)
                    : ($listener->uniqueId ?? null);

                $job->uniqueFor = method_exists($listener, 'uniqueFor')
                    ? $listener->uniqueFor(...$data)
                    : ($this->getAttributeValue($listener, UniqueFor::class, 'uniqueFor') ?? 0);
            }

            if (! is_null($this->getAttributeValue($listener, DebounceFor::class, 'debounceFor'))) {
                $job->debounceId = method_exists($listener, 'debounceId')
                    ? $listener->debounceId(...$data)
                    : ($listener->debounceId ?? null);
            }
        });
    }

    /**
     * Remove a set of listeners from the dispatcher.
     *
     * @param  string  $event
     * @return void
     */
    public function forget($event)
    {
        $this->directListenerPlans = [];

        if (str_contains($event, '*')) {
            unset($this->wildcards[$event]);
        } else {
            unset($this->listeners[$event]);
        }

        foreach ($this->wildcardsCache as $key => $listeners) {
            if (Str::is($event, $key)) {
                unset($this->wildcardsCache[$key]);
            }
        }
    }

    /**
     * Forget all of the pushed listeners.
     *
     * @return void
     */
    public function forgetPushed()
    {
        foreach ($this->listeners as $key => $value) {
            if (str_ends_with($key, '_pushed')) {
                $this->forget($key);
            }
        }
    }

    /**
     * Get the queue implementation from the resolver.
     *
     * @return \Illuminate\Contracts\Queue\Queue
     */
    protected function resolveQueue()
    {
        return call_user_func($this->queueResolver);
    }

    /**
     * Set the queue resolver implementation.
     *
     * @param  callable(): \Illuminate\Contracts\Queue\Queue  $resolver
     * @return $this
     */
    public function setQueueResolver(callable $resolver)
    {
        $this->queueResolver = $resolver;

        return $this;
    }

    /**
     * Get the database transaction manager implementation from the resolver.
     *
     * @return \Illuminate\Database\DatabaseTransactionsManager|null
     */
    protected function resolveTransactionManager()
    {
        return call_user_func($this->transactionManagerResolver);
    }

    /**
     * Set the database transaction manager resolver implementation.
     *
     * @param  (callable(): (\Illuminate\Database\DatabaseTransactionsManager|null))  $resolver
     * @return $this
     */
    public function setTransactionManagerResolver(callable $resolver)
    {
        $this->transactionManagerResolver = $resolver;

        return $this;
    }

    /**
     * Execute the given callback while deferring events, then dispatch all deferred events.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @param  string[]|null  $events
     * @return TResult
     */
    public function defer(callable $callback, ?array $events = null)
    {
        $wasDeferring = $this->deferringEvents;
        $previousDeferredEvents = $this->deferredEvents;
        $previousEventsToDefer = $this->eventsToDefer;

        $this->deferringEvents = true;
        $this->deferredEvents = [];
        $this->eventsToDefer = $events;

        try {
            $result = $callback();

            $this->deferringEvents = false;

            foreach ($this->deferredEvents as $args) {
                $this->dispatch(...$args);
            }

            return $result;
        } finally {
            $this->deferringEvents = $wasDeferring;
            $this->deferredEvents = $previousDeferredEvents;
            $this->eventsToDefer = $previousEventsToDefer;
        }
    }

    /**
     * Determine if the given event should be deferred.
     *
     * @return bool
     */
    protected function shouldDeferEvent(string $event)
    {
        return $this->deferringEvents && ($this->eventsToDefer === null || in_array($event, $this->eventsToDefer));
    }

    /**
     * Gets the raw, unprepared listeners.
     *
     * @return array<string, callable|array|class-string|null>
     */
    public function getRawListeners()
    {
        return $this->listeners;
    }
}
