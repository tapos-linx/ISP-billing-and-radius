# P0-14 Complete OLT/ONU Management - Implementation Plan

## Defect B Fix - OltDeviceResource
- [x] Add missing `snmp_community` field to OltDeviceResource form (encrypted)
- [x] Ensure `auth_secret` and `snmp_community` are never exposed in plain text
- [x] Remove duplicate `OltResource` that uses `OltDevice` model (OltResource now uses `Olt` model)

## OltResource (using Olt model)
- [x] Create proper OltResource using `Olt` model (table: olts, pk: id)
- [x] Add encrypted fields: `snmp_community`, `auth_secret`
- [x] Create pages: ListOlts, CreateOlt, EditOlt, ViewOlt

## OnuResource Enhancements
- [x] Verify OnuProvisioningPage works with OltManagerService
- [x] Verify OnuReplacementPage works with OltManagerService
- [x] Ensure vendor filtering only allows BDCOM, CDATA, Huawei, VSOL, ZTE
- [x] Connect provisioning/replacement actions to actual GPON drivers

## Security
- [x] Verify all encrypted fields (snmp_community, auth_secret) are properly cast
- [x] Ensure SNMP communities never exposed in UI/API responses (absent from table columns + no API Resource)
- [x] Add password field masking for auth_secret

## Feature Tests
- [x] Add tests for OltResource (tenant isolation, authorization)
- [x] Add tests for OltDeviceResource (tenant isolation, authorization)
- [x] Add tests for OnuProvisioningPage and OnuReplacementPage
- [x] Verify vendor filtering tests pass
- [x] Test GPON driver integration (dry-run mode)