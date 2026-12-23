---
title: Panel authentication
type: overview
domain: authentication
status: implemented
related: [panel-security.md]
source_paths: [src/LandlordPanelProvider.php, src/MultitenancyKitServiceProvider.php]
test_paths: [tests/Feature/PanelSecurityTest.php]
---

The kit owns the landlord panel and configures a separate tenant guard. Each host owns its tenant panel and decides who can manage the tenant's policy. See [panel security](panel-security.md) for enrolment, support access and recovery. Account provisioning and user sync are described in the [README](../../../README.md), not yet as separate feature pages. Consumer-specific authentication outside Filament is outside this kit.
