# Changelog

All notable changes to the package will be documented in this file.

## [v1.5](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.5) - 2026-12-30

- Support RankingCoach addon packages (e.g. ads budgets) as an extra subscription on the
  user holding the customer's existing subscription, instead of creating a new user
- Scope RankingCoach suspend()/unSuspend()/terminate()/getStatus() to a single subscription
  for addon services, leaving the customer's other subscriptions untouched
- Fix RankingCoach changePackage() replacing an addon subscription instead of the base one
- Support RankingCoach changePackage() on an addon service, to move between ads budget
  tiers, targeting that subscription alone and keeping the service's own identifier
- Make RankingCoach create() idempotent for addons, so a retried request cannot duplicate
  a billable subscription
- Normalise whitespace in customer name before deriving RankingCoach firstname/lastname

## [v1.4.2](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.4.2) - 2026-07-30

- Remove incorrect validation of `customer_email` in RankingCoach create()
- Fix RankingCoach login()

## [v1.4.1](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.4.1) - 2025-11-25

- Widen illuminate/support version requirement

## [v1.4](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.4) - 2025-11-25

- Add optional `service_id` to CreateParams
- Use `service_id` as external_id during RankingCoach create()
- Fix RankingCoach create() usage of package_identifier
- Fix RankingCoach changePackage() for suspended accounts

## [v1.3](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.3) - 2025-11-18

- Add Ranking Coach provider

## [v1.2](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.2) - 2024-05-09

- Update for PHP 8.1+ and base library v4
- Add static analyser and docker environment

## [v1.1](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.1) - 2023-09-28

- Add changePackage() function

## [v1.0](https://github.com/upmind-automation/provision-provider-seo/releases/tag/v1.0) - 2023-09-19

Forked from [upmind/provision-provider-auto-login](https://github.com/upmind-automation/provision-provider-auto-login/releases/tag/v4.0)
