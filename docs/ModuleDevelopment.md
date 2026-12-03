# Developing phpList modules (plugins)

In phpList, plugins are called **modules**. They are Composer packages which
have the type `phplist-module`.

## Bundle and route configuration

If your module provides any Symfony bundles, the bundle class names need to be
listed in the `extra` section of the module's `composer.json` like this:

```json
{
  "extra": {
    "phplist/core": {
      "bundles": [
        "Symfony\\Bundle\\FrameworkBundle\\FrameworkBundle",
        "PhpList\\Core\\EmptyStartPageBundle\\EmptyStartPageBundle"
      ]
    }
  }
}
```

Please note that the key of the section with `extra` needs to always be
`phplist/core`, not the name of your module package. Please have a
look at the
[`composer.json` in the `rest-api` module](https://github.com/phpList/rest-api/blob/master/composer.json)
for an example.

Similarly, if your module provides any routes, those also need to be listed in
the `extra` section of the module's `composer.json` like this:

```json
{
  "extra": {
    "phplist/core": {
      "routes": {
        "homepage": {
          "resource": "@EmptyStartPageBundle/Controller/",
          "type": "attribute"
        }
      }
    }
  }
}
```

You can also provide system configuration for your module:

```json
{
  "extra": {
    "phplist/core": {
      "configuration": {
        "framework": {
          "default_locale": "en"
        }
      }
    }
  }
}
```

It is recommended to define the routes using
[attributes](https://symfony.com/doc/current/routing.html#creating-routes-as-attributes)
in the controller classes so that the route configuration in the composer.json
is minimal.

## Accessing the database

For accessing the phpList database tables from a module, please use the
[Doctrine](http://www.doctrine-project.org/) model and repository classes
stored in `src/Domain/` in the `phplist/core` package (this
package). See the [class structure](ClassStructure.md) and the
[domain entities](DomainModel/Entities.md) for an overview.

For accessing a repository, please have it injected via
[dependency injection](https://symfony.com/doc/current/components/dependency_injection.html).
Please do not get the repository directly from the entity manager as this would
skip dependency injection for that repository, causing those methods to break
that rely on other services having been injected.

Currently, only a few database tables are mapped as models/repositories. If you
need a model or a repository method that still is missing, please
[submit a pull request](https://github.com/phpList/core/pulls) or
[file an issue](https://github.com/phpList/core/issues).

## Accessing the phpList data from third-party applications

To access the phpList data from a third-party application (i.e., not from a
phpList module), please use the
[REST API](https://github.com/phpList/rest-api).
