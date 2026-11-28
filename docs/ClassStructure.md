# Class structure

All production classes live under `src/`, and all tests (`Unit`, `Integration`, `System`) live under `tests/`.

## Core/
Core runtime and DI wiring.
- Bootstrap: entry point that bootstraps the phpList core system and configures the application.
- ApplicationKernel, ApplicationStructure: Symfony kernel and structure configuration.
- Compiler passes (BounceProcessorPass, DoctrineMappingPass), environment helpers, parameter providers, and Doctrine listeners (`Core/Doctrine`).

## Composer/
Integration with Composer.
- ScriptHandler, ModuleFinder, PackageRepository: helpers invoked by Composer scripts and for module discovery.

## Domain/
Domain logic organized by sub‑domains (Analytics, Common, Configuration, Identity, Messaging, Search, Subscription).
Each sub‑domain follows similar conventions:
- Model/: Domain entities/value objects. Contains business logic; no direct DB access.
- Repository/: Reading/writing models and other DB queries.
- Service/: Domain services and orchestration.
- Command/, Message/, MessageHandler/, Validator/: console commands, Messenger messages and handlers, validators (where the area needs them).
- Exception/: Domain‑specific exceptions.

Bounce processing lives in `Domain/Messaging` (commands and services such as `BounceActionResolver` and `ConsecutiveBounceHandler`). Authentication and password hashing (`Authentication`, `HashGenerator`) live in `Domain/Identity/Service`.

## EmptyStartPageBundle/
A minimal Symfony bundle providing an empty start page.
- Controller/: Controllers for the bundle.

## Migrations/
Doctrine Migrations, with separate MySQL and PostgreSQL versions extending `AbstractPrefixedMigration`.

## Routing/
Routing extensions and loaders.
- ExtraLoader: additional/dynamic route loading.

## DependencyInjection/
The `PhpListCoreExtension` that loads the bundle's service configuration (the bundle class is `PhpListCoreBundle`).

## TestingSupport/
Utilities to support tests.
- Traits/: Reusable traits and helpers used in the test suite.

