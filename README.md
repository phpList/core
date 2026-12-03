# phpList Core Module

[![Build Status](https://github.com/phpList/core/workflows/phpList%20Core%20Build/badge.svg)](https://github.com/phpList/core/actions)
[![Latest Stable Version](https://poser.pugx.org/phplist/core/v/stable.svg)](https://packagist.org/packages/phpList/core)
[![Total Downloads](https://poser.pugx.org/phplist/core/downloads.svg)](https://packagist.org/packages/phpList/core)
[![Latest Unstable Version](https://poser.pugx.org/phplist/core/v/unstable.svg)](https://packagist.org/packages/phpList/core)
[![License](https://poser.pugx.org/phplist/core/license.svg)](https://packagist.org/packages/phpList/core)

## About phpList

phpList is an open source newsletter manager. This project is a rewrite of the
[original phpList](https://github.com/phpList/phplist3).

## About this package

This is the core module of phpList 4, currently in alpha stage. It provides the following functionality:

* Database access via Doctrine models and repositories (and raw SQL for performance-critical parts)
* Routing (which the web frontend and REST API use)
* Authentication (which the web frontend and REST API use)
* Logging (including Graylog integration for centralized logging)
* Command line interface for maintenance tasks
* Database schema creation and updates
* Asynchronous email sending using Symfony Messenger

Please note that this module does not provide a web frontend or a REST API.
There are separate modules for these purposes:
* [`phpList/web-frontend`](https://github.com/phpList/web-frontend)
* [`phpList/rest-api`](https://github.com/phpList/rest-api)

This module should not be modified locally. It should be updated via Composer.

## Requirements

* PHP 8.2 or higher
* Symfony 7.4 components
* Doctrine ORM 3.3

## Installation

Since this package is only a service required to run a full installation of **phpList 4**, the recommended way of installing this package is to run `composer install` from within the [phpList base distribution](https://github.com/phpList/base-distribution) which requires this package. [`phpList/base-distribution`](https://github.com/phpList/base-distribution) contains detailed installation instructions in its [README](https://github.com/phpList/base-distribution/blob/master/README.md).

## Contributing to this package

Contributions to phpList repositories are highly welcomed! To get started please take a look at the [contribution guide](.github/CONTRIBUTING.md). It contains everything you would need to make your first contribution including how to run local style checks and run tests.

### Code of Conduct

This project adheres to a [Contributor Code of Conduct](CODE_OF_CONDUCT.md).
By participating in this project and its community, you are expected to uphold
this code.

## Documentation

Architecture and domain:
* [Class structure overview](docs/ClassStructure.md)
* [Domain model diagram](docs/DomainModel/DomainModel.svg) and [description of the domain entities](docs/DomainModel/Entities.md)

Features and configuration:
* [Mailer transports](docs/MailerTransports.md) - configuring Gmail, Amazon SES, Mailchimp, and SendGrid
* [Asynchronous email sending](docs/AsyncEmailSending.md) - queuing email delivery with Symfony Messenger
* [Scheduling](docs/Scheduling.md) - running recurring tasks with the Symfony Scheduler or crontab
* [Graylog integration](docs/Graylog.md) - centralized log management
* [Elasticsearch-backed search for big tables](docs/ElasticsearchSearch.md) - dual-write to the database and Elasticsearch, reading from Elasticsearch only

Development:
* [Development guide](docs/Development.md) - running the web server, changing the database schema, translations
* [Developing phpList modules (plugins)](docs/ModuleDevelopment.md) - bundles, routes, database access, third-party access
* [Generating class API docs](PHPDOC.md) - regenerating the phpDocumentor output

## Copyright

phpList is copyright (C) 2000-2026 [phpList Ltd](https://www.phplist.com/).
