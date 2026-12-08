<p align="center">
  <img alt="FastLara" src="resources/branding/logo-banner.png" width="500">
</p>

<p align="center"><strong>Same Laravel. More performance.</strong></p>

<p align="center">
  A performance-focused distribution of Laravel. Run your existing applications faster with less overhead.
</p>

<p align="center"><strong>Fully sponsored by</strong></p>

<p align="center">
  <a href="https://layeron.dev">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="resources/branding/layeron-dark.png">
      <img alt="Layeron" src="resources/branding/layeron-light.png" width="160">
    </picture>
  </a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#features">Features</a> ·
  <a href="#benchmarks">Benchmarks</a> ·
  <a href="#configuration">Configuration</a> ·
  <a href="#compatibility">Compatibility</a>
</p>

<p align="center">
  <img alt="Developer preview" src="https://img.shields.io/badge/status-developer_preview-FF2D20">
  <img alt="PHP 8.3+" src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white">
  <img alt="Laravel 13" src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white">
  <img alt="MIT license" src="https://img.shields.io/badge/license-MIT-green">
</p>

## What is FastLara?

FastLara is an independent performance-focused distribution of Laravel, built to accelerate existing applications while retaining the Laravel API, Composer package names and `Illuminate` namespaces.

FastLara releases will follow the corresponding Laravel version numbers one-to-one.

This repository contains the core `laravel/framework` package. Visit the [FastLara project](https://github.com/FastLara/fastlara) for the complete distribution.

Keep your controllers, models, middleware and business logic. FastLara reduces repeated work, database round trips, allocations and worker overhead.

## Features

- **Eloquent:** accelerated model hydration, attribute access, serialization, dirty tracking and eager loading.
- **Automatic relationship hydration:** eligible `belongsTo` relationships and pagination counts can be loaded in a single SQL query.
- **Database:** faster SQL compilation, binding preparation, bulk operations and optional native prepared statement reuse.
- **HTTP:** indexed route matching, faster middleware ordering and request initialization.
- **Container and events:** reduced reflection and dependency resolution overhead.
- **Validation and API resources:** faster wildcard validation and conditional resource processing.
- **Queues:** faster payload processing and job dispatch.
- **Octane:** reduced worker lifecycle overhead and an optional direct FrankenPHP runtime.
- **Serializable Closure:** bounded closure templates to reduce repeated deserialization work and memory retention.

## Benchmarks

**8.3× higher peak HTTP throughput** in the Chirper development benchmark.

| HTTP throughput | Peak successful RPS |
| --- | ---: |
| Original Laravel (historical baseline) | 137 |
| FastLara | **1,141.6** |

| Framework operation | Speedup |
| --- | ---: |
| Route matching (10,000 routes) | 61.3× |
| Eloquent scalar hydration | 7.6× |
| Model serialization | 3.7× |
| Dirty tracking | 3.1× |

The unchanged Chirper workload uses Eloquent, MySQL and compressed JSON. FastLara was tested with one logical CPU, four FrankenPHP workers, PHP 8.5.13, a 64 MiB tracing JIT buffer and 500 requests per worker. The peak is a ten-second overload window with dropped iterations, not sustainable throughput. Internal measurements are isolated benchmarks; historical runtime settings may differ.

## Installation

Create a FastLara application with Composer:

```bash
composer create-project fastlara/laravel my-app
```

FastLara is currently in developer preview. The command will be available after publication on Packagist.

### Existing Laravel 13 applications

After publication, existing Laravel 13 applications will be able to install the compatible framework distribution:

```bash
composer remove laravel/framework --no-update
composer require fastlara/framework --with-all-dependencies
```

Other packages:

- [Framework](https://github.com/FastLara/framework)
- [Octane](https://github.com/FastLara/octane)
- [Serializable Closure](https://github.com/FastLara/serializable-closure)

## Configuration

General framework optimizations are available by default. Enable the experimental fast paths through environment variables:

```dotenv
FASTLARA_HYDRATION=scalar
FASTLARA_PREPARED_READS=1
FASTLARA_OCTANE_DIRECT=1
```

| Setting | Description |
| --- | --- |
| `FASTLARA_HYDRATION=scalar` | Automatically accelerates eligible Eloquent model and relationship hydration. Results remain full Eloquent models. |
| `FASTLARA_PREPARED_READS=1` | Reuses up to 16 native prepared statements per eligible MySQL connection, with fresh execution and bindings on every read. |
| `FASTLARA_OCTANE_DIRECT=1` | Runs FrankenPHP directly without the resident Artisan supervisor when supported. |

Scalar hydration learns supported relationships automatically, without per-model or per-relation configuration. Unsupported operations use Laravel's ordinary execution path.

Object hydration is the default and can be explicitly selected with `FASTLARA_HYDRATION=object`. Prepared reads and direct mode are disabled by default. The narrower `FASTLARA_JOIN_STATEMENTS=1` option enables prepared statement reuse only for eligible scalar JOIN reads.

Rebuild cached configuration and restart long-running workers after changing settings.

## Compatibility

FastLara retains the original public API and ecosystem package identities. Compatibility and request isolation are core requirements, and optimizations use conservative eligibility checks for custom behavior.

The upstream test suites and additional regression tests are retained. FastLara is in developer preview; full compatibility and production readiness are not yet established.

## License

The underlying packages are available under the MIT license: [Framework](https://github.com/FastLara/framework/blob/13.x/LICENSE.md), [Octane](https://github.com/FastLara/octane/blob/2.x/LICENSE.md) and [Serializable Closure](https://github.com/FastLara/serializable-closure/blob/fastlara-2.x/LICENSE.md).

FastLara builds on the work of Taylor Otwell and the Laravel contributor community. It is an independent project and is not affiliated with or endorsed by Laravel.
