<?php

namespace Illuminate\Routing;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline as BasePipeline;
use Throwable;

use function is_callable;
use function is_object;
use function is_string;

/**
 * This extended pipeline catches any exceptions that occur during each slice.
 *
 * The exceptions are converted to HTTP responses for proper middleware handling.
 */
class Pipeline extends BasePipeline
{
    /**
     * Compile string middleware into slices with their arguments already parsed.
     *
     * @return \Closure
     */
    protected function carry()
    {
        $carry = parent::carry();

        // Subclasses may customize parsing, resolution, or the middleware method.
        if (static::class !== self::class) {
            return $carry;
        }

        return function ($stack, $pipe) use ($carry) {
            if (! is_string($pipe)) {
                return $carry($stack, $pipe);
            }

            if (! str_contains($pipe, ':')) {
                return function ($passable) use ($stack, $pipe) {
                    try {
                        if (is_callable($pipe)) {
                            return $pipe($passable, $stack);
                        }

                        $middleware = $this->getContainer()->make($pipe);

                        $carry = method_exists($middleware, $this->method)
                            ? $middleware->{$this->method}($passable, $stack)
                            : $middleware($passable, $stack);

                        return $this->handleCarry($carry);
                    } catch (Throwable $e) {
                        return $this->handleException($passable, $e);
                    }
                };
            }

            [$name, $parameters] = $this->parsePipeString($pipe);

            return function ($passable) use ($stack, $pipe, $name, $parameters) {
                try {
                    // Callable strings and container bindings are resolved at execution time.
                    if (is_callable($pipe)) {
                        return $pipe($passable, $stack);
                    }

                    $middleware = $this->getContainer()->make($name);

                    $carry = method_exists($middleware, $this->method)
                        ? $middleware->{$this->method}($passable, $stack, ...$parameters)
                        : $middleware($passable, $stack, ...$parameters);

                    return $this->handleCarry($carry);
                } catch (Throwable $e) {
                    return $this->handleException($passable, $e);
                }
            };
        };
    }

    /**
     * Handles the value returned from each pipe before passing it to the next.
     *
     * @param  mixed  $carry
     * @return mixed
     */
    protected function handleCarry($carry)
    {
        return $carry instanceof Responsable
            ? $carry->toResponse($this->getContainer()->make(Request::class))
            : $carry;
    }

    /**
     * Handle the given exception.
     *
     * @param  mixed  $passable
     * @return mixed
     *
     * @throws \Throwable
     */
    protected function handleException($passable, Throwable $e)
    {
        if (! $this->container->bound(ExceptionHandler::class) ||
            ! $passable instanceof Request) {
            throw $e;
        }

        $handler = $this->container->make(ExceptionHandler::class);

        $handler->report($e);

        $response = $handler->render($passable, $e);

        if (is_object($response) && method_exists($response, 'withException')) {
            $response->withException($e);
        }

        return $this->handleCarry($response);
    }
}
