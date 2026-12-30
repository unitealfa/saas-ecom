"""A7 conservative reviewed seeder planner. No database operations.
F07: fixed hashes for known direct dependencies; indirect dependencies are not exhaustive.
"""
import argparse, hashlib, json, os, re, sys
from pathlib import Path
from AydraSeederAudit import file_bytes, discover

SPECS = {'ActivityPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                               'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                              'path': 'database/seeders/Central/ActivityPermissionSeeder.php',
                              'sha256': '4f4fa2f70c302b7711d736999a8a6a0af945842b70b29255b9da8d7e97c1d608'},
 'BillingPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                              'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                             'path': 'database/seeders/Central/BillingPermissionSeeder.php',
                             'sha256': '6d3e4e906540dbe1ee44f1a61f21b7f05dea97bd53b87632edf6e9427cbaf4f9'},
 'CarrierMappingPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                     'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                                    'path': 'database/seeders/Central/CarrierMappingPermissionSeeder.php',
                                    'sha256': 'a8815c4158b3d568bda949ebda608dc9ee105179ed215fd2833b2e202bfa8925'},
 'CarrierPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                              'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                             'path': 'database/seeders/Central/CarrierPermissionSeeder.php',
                             'sha256': 'c1038e885631a8488eb7cbf631eaf69a6f3bca6d749a7638e852bc38f97069f9'},
 'CartLifetimeFeatureSeeder': {'dependencies': {'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3',
                                                'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47',
                                                'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9',
                                                'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d'},
                               'path': 'database/seeders/Central/CartLifetimeFeatureSeeder.php',
                               'sha256': '0711110f9c7356813148c6abb8043e0a2c7f94d48646e2cb486d6eb3c2791b54'},
 'CountrySeeder': {'dependencies': {'app/Models/Central/Countries/Country.php': '5cd36450d2d8b2a4d8b87e4133590726f73720e3f17b4bd0eb4f5e37e5cdf67a'},
                   'path': 'database/seeders/Central/CountrySeeder.php',
                   'sha256': '70e75c625a527d60ef15f6e9c18900016bb326c1e39a89e2b86219b780c67ee2'},
 'CreditNotePermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                 'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                                'path': 'database/seeders/Central/CreditNotePermissionSeeder.php',
                                'sha256': '921eeec0fcc5e7a3943a1a14a7f25582cdd218cba3e105e4baa504bb3c9492d8'},
 'DashboardPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                               'path': 'database/seeders/Central/DashboardPermissionSeeder.php',
                               'sha256': '14450070c173ecc0ae3e70c1d4447e1dbfb60019d6144382139970c5e84ca0f0'},
 'DeliveryPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                               'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                              'path': 'database/seeders/Central/DeliveryPermissionSeeder.php',
                              'sha256': '7bf08f9f507a26ac8bbbc8858ca10a2a59e860d0b0565eb6e4592bd7a02d7b6d'},
 'DeploymentPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                 'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                                'path': 'database/seeders/Central/DeploymentPermissionSeeder.php',
                                'sha256': '1553d34fc29929bd30c1998189dd4bae85bc780b2f0833a9db5c6e50363f9998'},
 'DomainPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                             'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                            'path': 'database/seeders/Central/DomainPermissionSeeder.php',
                            'sha256': '50533d03c8a00b4c533f2fc3580658b5847541b02d6d5086f32b59770b1a3f83'},
 'DomainQuotaFeatureSeeder': {'dependencies': {'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3',
                                               'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47',
                                               'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9',
                                               'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d'},
                              'path': 'database/seeders/Central/DomainQuotaFeatureSeeder.php',
                              'sha256': 'd3c1a121afac5065e805a0c91685703221b9455811a4fbd7c96001cbf20b04f9'},
 'FeaturePermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                              'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                             'path': 'database/seeders/Central/FeaturePermissionSeeder.php',
                             'sha256': '0584bccb65e0ff81af86e006c938cb459568a8c5c80ae5ec740534e13d05ed23'},
 'GeographyPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                               'path': 'database/seeders/Central/GeographyPermissionSeeder.php',
                               'sha256': '1faf0feec956edc25173e27e07ef0677330e4a3a47297dd307d04764247e56df'},
 'InvoicePermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                              'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                             'path': 'database/seeders/Central/InvoicePermissionSeeder.php',
                             'sha256': '456a20631bd4ed4c8e31cdfa228129d53db436276181540e6dad25475d47aa97'},
 'MediaPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                            'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                           'path': 'database/seeders/Central/MediaPermissionSeeder.php',
                           'sha256': 'a1c232288a4086ffee731490ec42dab9b47b6939a290e7b75cfc664e71bdf8cb'},
 'OperationsPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                 'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                                'path': 'database/seeders/Central/OperationsPermissionSeeder.php',
                                'sha256': 'c3e1aeb15f72e1bd6b1cc982a63994ef167aaa363987200a438b81ba4c25a7ce'},
 'PaymentPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                              'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                             'path': 'database/seeders/Central/PaymentPermissionSeeder.php',
                             'sha256': '80929d0c4be9cabdce808a197b7f7fddf207a47ba113197c36f68c28963c9f57'},
 'PickupPointPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                  'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                                 'path': 'database/seeders/Central/PickupPointPermissionSeeder.php',
                                 'sha256': '0a71d3fc1f0adae093cc7ed14327c685d0e47ba0686b4230a9de2d0448fb85ce'},
 'PlanPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                           'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                          'path': 'database/seeders/Central/PlanPermissionSeeder.php',
                          'sha256': 'bee4f20dc4f3afa9e90c4b686567b50b9d00b97b585f8bb6fb0128e83bab4c27'},
 'ProductQuotaFeatureSeeder': {'dependencies': {'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3',
                                                'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47',
                                                'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9',
                                                'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d'},
                               'path': 'database/seeders/Central/ProductQuotaFeatureSeeder.php',
                               'sha256': '9f5a502259704a4109ed0b41c0c1438d27cb8663ebe06577a7d83e661403eccc'},
 'QuotaPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                            'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                           'path': 'database/seeders/Central/QuotaPermissionSeeder.php',
                           'sha256': 'ffc1c05dcd5deb76d429298ad9b03f529157f141b89e50e49436057c9a312b83'},
 'SamexShippingRateSeeder': {'dependencies': {'app/Enums/Central/Geography/GeoZoneTypeEnum.php': '1f4e2f4542de381bc509cf7857c5325d592fa424b4526eda7638771df51bbb45',
                                              'app/Models/Central/Countries/Country.php': '5cd36450d2d8b2a4d8b87e4133590726f73720e3f17b4bd0eb4f5e37e5cdf67a',
                                              'app/Models/Central/Geography/GeographicArea.php': '1f32e9a6f14120418397a3299807d957acf22683c514c66e624ed9cc5d57c50f',
                                              'app/Models/Central/Shipping/ShippingCarrier.php': 'e8ea55ac7373cb1d9d4bdf7d4e406265833a2424c5c0cf4975a240f0f2b28b98',
                                              'app/Models/Central/Shipping/ShippingRate.php': '64ba9e96ad2e5bb7568076c86887ae34a17ae172c8bd2e902edf930e120cf90e',
                                              'app/Services/Central/Shipping/ShippingRateCatalog.php': '208baac2320076a67ec31a23e3ae502edccd5b7f33ec947310401ccc8b28a129',
                                              'database/data/shipping/samex-wilayas.json': '99364d8365e56cfd284e4d1398fa927e687ec3a50ecc882cf8bd7e0fdb153333',
                                              'database/seeders/Central/ShippingCarrierSeeder.php': 'c52429fb49d4d775ef68ec473ee79d5e833e63c6bae9b3f4468e919198ccbb9d'},
                             'path': 'database/seeders/Central/SamexShippingRateSeeder.php',
                             'sha256': '0e6c21aeaf62f988b2e198a2e69adf46f2465c5d343f60c6aa138e4c44cc2e33'},
 'SubscriptionPermissionSeeder': {'dependencies': {'app/Models/Central/Permissions/Permission.php': '94d0c10c2e2b4594110285042893d8c83e2cb4de25ec197647b0aea2d8f99b10',
                                                   'app/Services/Central/Roles/CentralRoleCatalog.php': 'ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985'},
                                  'path': 'database/seeders/Central/SubscriptionPermissionSeeder.php',
                                  'sha256': '938d634636f8feabd78b6934dd97ef52d340d3e7e8167d565131c50e880a48f6'},
 'TenantTeamQuotaFeatureSeeder': {'dependencies': {'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3',
                                                   'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47',
                                                   'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9',
                                                   'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d'},
                                  'path': 'database/seeders/Central/TenantTeamQuotaFeatureSeeder.php',
                                  'sha256': '20dbc35dab4a3b96a5b0f082fe74b895f69f14d5dd46787cb8575dbf0fd6f639'}}

SPECS['TenantShippingQuotaFeatureSeeder'] = {'dependencies': {
    'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3',
    'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47',
    'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9',
    'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d',
}, 'path': 'database/seeders/Central/TenantShippingQuotaFeatureSeeder.php',
    'sha256': '7968e8177edd2092491e20a5cc45fe09afe90566c6af7f78ff9b9852da802c7c',
    'models': [['App\\Models\\Central\\Features\\Feature', ['code']]]}

SPECS['LandingPageQuotaFeatureSeeder'] = {'dependencies': {'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3', 'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47', 'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9', 'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d'}, 'path': 'database/seeders/Central/LandingPageQuotaFeatureSeeder.php', 'sha256': '94e9c7930eabec58e8611f88dc6ca97dfa26ae706200ca72ab5bce53fdf1e91c'}

def digest(x):
    return hashlib.sha256(x).hexdigest()

def canonical(x):
    return json.dumps(x, sort_keys=True, separators=(',', ':'), ensure_ascii=True).encode('ascii')

FREE_PLAN_SOURCES = {
    'database/seeders/Central/FreePlanSeeder.php': '57b8ae93ca6c2090cc67ff18b4bafb917608fdaba41c5611b5875fc0c9ca5009',
    'app/Services/Central/Plans/FreePlanCatalog.php': '62f0fef6b81f8f28810dd386bfa30efd29df16c18b9651aae6eb7263aa8e8ec9',
    'app/Models/Central/Features/Feature.php': 'ff1322f92da0efb9d9f5bd6f79ae97e43d1fe6928d7cea48a9caf973da5e083d',
    'app/Models/Central/Plans/Plan.php': 'c69a15de2f444ec4be7e9891f86cefed6e549da60b59b430a5ffd9c6731565f5',
    'app/Models/Central/Plans/PlanFeature.php': '375930da43e5625edafe40918ee4f56ad7668fd1800713986ee1be0adfa1429a',
    'app/Services/Central/Plans/PublicPlanCatalog.php': 'c3016c574aad7ee0d7cfb60c74078def0822993e1d6432ba13f36cf7643b98f0',
    'app/Concerns/HasPublicUuid.php': '72a6f5d64983cceb437fa3d89dadcf83a3e2faa1f5ef1ce3dbec81b6ddf31928',
    'app/Models/Central/Audit/Activity.php': '1829a6599db0518da65bc1f0a6acfa609cdbedd3aadd8d7c5b4218a08856c820',
    'app/Concerns/HasActivityMetadata.php': '87cdda4ddd71483f92a073e73068a1278652042aa399627282e06c8aecbf3ba2',
    'app/Services/ReferenceCacheGeneration.php': '7e1b2c4bff77f149b3a062a7efa38950477bb983cc688595fea295ca30b88d2a',
    'app/Enums/Central/Features/PeriodEnum.php': '4f6fff8dc3b0c7f09dccaecddb88f86bec8031bc0f63d08b693147b070571cf3',
    'app/Enums/Central/Features/QuotaScopeEnum.php': '46b0f6480515fbea173c6662f1b6df7800b3a9da7d20a13ee42ebd55c9f71e47',
    'app/Enums/Central/Features/ValueTypeEnum.php': 'ba6f32a6760b8fb3739f57a130ab38bc9727272c94451d0c253f8f0870fb1cf9',
}

def free_plan_qualification(repo):
    for path, expected in FREE_PLAN_SOURCES.items():
        require(digest(file_bytes(repo / path)) == expected, 'FreePlanUpgrade source changed: '+path)
    return {'version':1,'kind':'free_plan_upgrade','sources':dict(FREE_PLAN_SOURCES),
            'signature':digest(canonical({'kind':'free_plan_upgrade','sources':FREE_PLAN_SOURCES}))}

def plan(repo):
    current=discover(repo/'database/seeders')
    selected=[]; blocked=[]
    for name, spec in SPECS.items():
        if current.get('Central/'+name+'.php')!=spec['sha256']:
            blocked.append(name+': unreviewed or missing source'); continue
        deps={}
        for rel, approved in spec['dependencies'].items():
            h=digest(file_bytes(repo/rel)); deps[rel]=h
            if approved is None or h!=approved:
                blocked.append(name+': changed reviewed dependency '+rel)
        entry={'name':name,'sha256':spec['sha256'],'dependencies':deps}
        if 'models' in spec:
            entry['models']=spec['models']
        entry['signature']=digest(canonical(entry)); selected.append(entry)
    if blocked: raise ValueError('; '.join(blocked))
    return {'version':1,'reviewed_count':len(SPECS),'selected':selected,
            'unqualified':sorted(set(current)-{'Central/'+n+'.php' for n in SPECS})}

# Observed executions only. A clone receipt alone never counts.
def require(ok, reason):
    if not ok:
        raise ValueError(reason)


def read_record(path):
    def unique(pairs):
        out = {}
        for k, v in pairs:
            require(k not in out, 'Duplicate journal key')
            out[k] = v
        return out
    return json.loads(file_bytes(path).decode('utf-8-sig'), object_pairs_hook=unique)


def free_record(path):
    from AydraSeederAudit import check_path
    require(check_path(path).stat().st_nlink == 1, 'Free plan evidence has multiple links')
    return read_record(path)


def validate_landing_grants(grants, per_product=False):
    expected = {'landing_pages', 'landing_page_urls_per_page'}
    if per_product:
        expected.add('landing_pages_per_product')
    require(isinstance(grants, dict) and set(grants) == expected, 'Invalid landing grants evidence')
    for value in grants.values():
        if value is None:
            continue
        require(isinstance(value, dict) and set(value) == {'is_active', 'limit'}
                and type(value['is_active']) is int and value['is_active'] in (0, 1)
                and (value['limit'] is None or (type(value['limit']) is int and 0 <= value['limit'] <= 9223372036854775807)),
                'Invalid landing grant values')
    return grants


def free_plan_evidence(folder, completed_path, server):
    from AydraSeederAudit import check_path
    from pathlib import PureWindowsPath
    import datetime
    folder = check_path(folder.absolute())
    completed_path = completed_path.absolute()
    require(completed_path.parent == folder, 'Free plan completion is outside DEV history')
    done = free_record(completed_path)
    result = done['result']; intent = done['intent']; run = result['run_id']
    require(re.fullmatch('[0-9a-f]{32}', run) and completed_path.name == 'maintenance-'+run+'-completed.json', 'Invalid free plan identity')
    prefix = folder / ('maintenance-'+run)
    plan_path = Path(str(prefix)+'-plan.json'); plan = free_record(plan_path)
    clone = free_record(Path(str(prefix)+'-clone.json')); started = free_record(Path(str(prefix)+'-started.json'))
    require(done.get('version') == 1 and done.get('kind') == 'a6_live_completed' and started == intent, 'Invalid free plan completion')
    require(intent.get('kind') == 'a6_live_intent' and intent.get('mode') == 'dev' and intent.get('run_id') == run
            and intent.get('server_uuid') == server and plan['snapshot']['server_uuid'] == server, 'Free plan server mismatch')
    require(plan.get('kind') == 'a6_maintenance_plan' and plan.get('version') == 1 and plan.get('run_id') == run
            and plan.get('free_plan_upgrade') is True and not plan.get('seed_additive') and not plan.get('seed_country')
            and plan['snapshot'].get('kind') == 'dev_data_state_snapshot'
            and plan['snapshot'].get('application_proof') is False and plan['snapshot'].get('execution_authorized') is False
            and not plan['snapshot']['databases']['aydra']['pending'], 'Mixed or invalid free plan')
    sources = plan.get('free_plan_sources')
    require(isinstance(sources, dict) and 'database/seeders/Central/FreePlanSeeder.php' in sources
            and all(isinstance(p, str) and re.fullmatch(r'(?:app|database)/[A-Za-z0-9_./-]+\.php', p)
            and '..' not in Path(p).parts and isinstance(h, str) and re.fullmatch('[0-9a-f]{64}', h) for p, h in sources.items()), 'Invalid free plan sources')
    ph = digest(file_bytes(plan_path))
    require(intent['plan_sha256'].lower() == ph and clone['plan_sha256'].lower() == ph, 'Free plan evidence hash mismatch')
    require(clone.get('kind') == 'a6_clone_result' and clone.get('version') == 1
            and clone['candidate_image'] == intent['candidate_image'] and clone['runner_sha256'] == intent['runner_sha256']
            and re.fullmatch('sha256:[0-9a-f]{64}', intent['candidate_image'])
            and re.fullmatch('[0-9a-f]{64}', intent['runner_sha256'])
            and digest(file_bytes(Path(str(prefix)+'-runner.php'))) == intent['runner_sha256'], 'Invalid free plan clone evidence')
    for record, target, repeat in [(clone['result'],'clone',True),(result,'dev',False)]:
        upgrade = record['free_plan_upgrade']
        require(record.get('version') == 1 and record.get('kind') == 'a6_maintenance_result' and record.get('status') == 'verified'
                and record.get('target') == target and record.get('run_id') == run and record.get('server_uuid') == server
                and record.get('central_applied') == [] and not record.get('seed_additive') and record.get('seed_country') is None
                and upgrade.get('sources') == sources and type(upgrade.get('created')) is int and upgrade['created'] == 1
                and type(upgrade.get('features')) is int and upgrade['features'] > 0 and upgrade.get('repeated') is repeat,
                'Invalid free plan execution evidence')
    require(clone['result']['free_plan_upgrade']['features'] == result['free_plan_upgrade']['features'], 'Free plan clone and live differ')
    free_source = sources.get('database/seeders/Central/FreePlanSeeder.php')
    if free_source in ('57b8ae93ca6c2090cc67ff18b4bafb917608fdaba41c5611b5875fc0c9ca5009', 'e879f542c3622aa757342246fa7a5f16c6fe9788e71b48e1650adda8d7eec1ca', '28a35b4371fe87a526c80c20079d3ad04358d129bf0d4091dd9dfb9ecdaac3e4', 'bdc1263cf76075d493087a95dfa72f8536e3e97a6002d311f9fcee6ba90f19e0'):
        per_product = free_source in ('57b8ae93ca6c2090cc67ff18b4bafb917608fdaba41c5611b5875fc0c9ca5009', '28a35b4371fe87a526c80c20079d3ad04358d129bf0d4091dd9dfb9ecdaac3e4', 'bdc1263cf76075d493087a95dfa72f8536e3e97a6002d311f9fcee6ba90f19e0')
        first = validate_landing_grants(clone['result']['free_plan_upgrade'].get('landing_grants'), per_product)
        second = validate_landing_grants(result['free_plan_upgrade'].get('landing_grants'), per_product)
        require(first == second, 'Free plan landing grants differ')
    require(done.get('free_plan_final_checks') == {'default_plan':True,'migration_ledger':True,'backup_integrity':True}, 'Free plan final checks missing')
    backup = Path(intent['backup']).absolute()
    require(backup.parent == folder and re.fullmatch(r'backup-\d{8}-\d{6}-[0-9a-f]{8}', backup.name)
            and plan['backup'] == backup.name, 'Invalid free plan backup identity')
    manifest_path = check_path(backup / 'backup-manifest.json')
    require(digest(file_bytes(manifest_path)).lower() == plan['backup_manifest_sha256'].lower(), 'Free plan backup manifest changed')
    manifest = free_record(manifest_path)
    require(manifest.get('schema') == 2 and manifest.get('mode') == 'dev' and manifest.get('files'), 'Invalid free plan backup manifest')
    seen = set()
    for item in manifest['files']:
        rel = PureWindowsPath(item['path'])
        require(not rel.is_absolute() and not rel.drive and all(part not in ('', '.', '..') for part in rel.parts), 'Invalid backup entry')
        name = str(rel).lower(); require(name not in seen, 'Duplicate backup entry'); seen.add(name)
        path = check_path(backup.joinpath(*rel.parts))
        require(path.is_file() and path.stat().st_nlink == 1 and path.stat().st_size == item['bytes'] and re.fullmatch('[0-9a-fA-F]{64}', item['sha256']), 'Invalid backup file')
        h = hashlib.sha256()
        with path.open('rb') as stream:
            for chunk in iter(lambda: stream.read(1024 * 1024), b''): h.update(chunk)
        require(h.hexdigest() == item['sha256'].lower(), 'Backup file integrity mismatch')
    recorded = datetime.datetime.fromisoformat(done['recorded_at'].replace('Z','+00:00'))
    require(recorded.tzinfo is not None, 'Free plan receipt timestamp missing timezone')
    return {'version':1,'kind':'free_plan_upgrade_receipt','run_id':run,'server_uuid':server,
            'signature':digest(canonical({'kind':'free_plan_upgrade','sources':sources})),
            'sources':sources,'backup':backup.name,'backup_manifest_sha256':plan['backup_manifest_sha256'].lower(),
            'plan_sha256':ph,'clone':clone['result']['free_plan_upgrade'],'live':result['free_plan_upgrade'],
            'final_checks':done['free_plan_final_checks'],'recorded_at':done['recorded_at'],'status':'verified'}


def scan_free_plan_receipts(folder, server, qualification):
    from AydraSeederAudit import check_path
    folder = check_path(folder.absolute())
    require(re.fullmatch('[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', server), 'Invalid free plan server UUID')
    found = []
    for started in sorted(folder.glob('maintenance-*-started.json')):
        match = re.fullmatch(r'maintenance-([0-9a-f]{32})-started\.json', started.name)
        require(match is not None, 'Invalid maintenance history filename')
        run = match.group(1); plan = read_record(folder / ('maintenance-'+run+'-plan.json'))
        if plan.get('free_plan_upgrade') is not True: continue
        completed = folder / ('maintenance-'+run+'-completed.json')
        receipt = folder / ('free-plan-'+run+'.json')
        require(completed.exists() and receipt.exists(), 'Incomplete free plan operation; recovery required')
        evidence = free_plan_evidence(folder, completed, server)
        require(free_record(receipt) == evidence, 'Free plan receipt mismatch')
        found.append(evidence)
    for receipt in folder.glob('free-plan-*.json'):
        require(any(receipt.name == 'free-plan-'+item['run_id']+'.json' for item in found), 'Orphan free plan receipt')
    found.sort(key=lambda item: (item['recorded_at'], item['run_id']))
    latest = found[-1] if found else None
    return {'version':1,'kind':'free_plan_history','server_uuid':server,'signature':qualification['signature'],
            'status':'never_executed' if latest is None else ('matching' if latest['signature'] == qualification['signature'] else 'sources_changed'),
            'last_run_id':latest['run_id'] if latest else None}


def validate_receipt(folder, completed_path, server):
    done = read_record(completed_path)
    result = done.get('result', {})
    seeds = result.get('seed_additive')
    if not seeds:
        return None  # legacy Country-only or migration-only receipt
    run = result.get('run_id', '')
    require(re.fullmatch('[0-9a-f]{32}',run) and completed_path.name == 'maintenance-'+run+'-completed.json','Invalid receipt filename')
    prefix = folder/('maintenance-'+run)
    plan_path = Path(str(prefix)+'-plan.json')
    plan = read_record(plan_path)
    clone = read_record(Path(str(prefix)+'-clone.json'))
    started = read_record(Path(str(prefix)+'-started.json'))
    intent = done['intent']
    require(done.get('version')==1 and done.get('kind')=='a6_live_completed' and intent==started,'Invalid live completion')
    require(intent.get('kind')=='a6_live_intent' and intent.get('mode')=='dev' and intent.get('run_id')==run,'Invalid intent')
    require(intent.get('server_uuid')==server and plan['snapshot']['server_uuid']==server,'Seeder receipt server mismatch')
    require(plan.get('version')==1 and plan.get('kind')=='a6_maintenance_plan' and plan.get('run_id')==run,'Invalid receipt plan')
    require(not plan.get('seed_country') and not plan['snapshot']['databases']['aydra']['pending'],'Mixed A7 receipt')
    ph = digest(file_bytes(plan_path))
    require(intent['plan_sha256'].lower()==ph and clone['plan_sha256'].lower()==ph,'Receipt plan hash mismatch')
    require(clone.get('kind')=='a6_clone_result' and clone.get('version')==1 and clone['candidate_image']==intent['candidate_image'] and clone['runner_sha256']==intent['runner_sha256'],'Receipt clone evidence mismatch')
    require(re.fullmatch('sha256:[0-9a-f]{64}',intent['candidate_image']) and re.fullmatch('[0-9a-f]{64}',intent['runner_sha256']),'Invalid image or runner identity')
    require(digest(file_bytes(Path(str(prefix)+'-runner.php')))==intent['runner_sha256'],'Receipt runner changed')
    selected = plan['seed_additive']; rehearsed=clone['result']
    for record,target,repeat in [(result,'dev',False),(rehearsed,'clone',True)]:
        require(record.get('version')==1 and record.get('kind')=='a6_maintenance_result' and record.get('run_id')==run and record.get('target')==target and record.get('status')=='verified' and record.get('server_uuid')==server and record.get('central_applied')==[],'Invalid seeder execution evidence')
        require(len(record['seed_additive'])==len(selected),'Receipt seed count mismatch')
        for a,w in zip(record['seed_additive'],selected):
            require(all(a[k]==w[k] for k in ('name','sha256','signature')) and a['existing_rows_preserved'] is True and a['repeated'] is repeat,'Invalid seeder evidence')
            require(re.fullmatch('[A-Za-z0-9_]+Seeder',w['name']) and re.fullmatch('[0-9a-f]{64}',w['sha256']) and isinstance(w['dependencies'],dict) and all(re.fullmatch('[0-9a-f]{64}',h) for h in w['dependencies'].values()),'Invalid seed signature inputs')
            signature_fields = ('name','sha256','dependencies') + (('models',) if 'models' in w else ())
            require(digest(canonical({k:w[k] for k in signature_fields}))==w['signature'],'Invalid seed signature')
            require(isinstance(a['tables'],dict) and a['tables'],'Missing table results')
            for t,v in a['tables'].items():
                require(re.fullmatch(r'aydra\.[A-Za-z0-9_]+',t) and all(type(v[k]) is int and v[k]>=0 for k in ('before','after','added')) and v['after']==v['before']+v['added'],'Invalid table results')
    require(len({w['name'] for w in selected})==len(selected),'Duplicate receipt seed')
    require(all(a['tables']==b['tables'] for a,b in zip(seeds,rehearsed['seed_additive'])),'Clone/live results differ')
    import datetime
    at = datetime.datetime.fromisoformat(done['recorded_at'].replace('Z','+00:00'))
    require(at.tzinfo is not None,'Missing receipt timezone')
    return at,run,selected


def pending_plan(current, folder, server):
    require(re.fullmatch('[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}',server),'Invalid server UUID')
    from AydraSeederAudit import check_path
    check_path(folder)
    receipts=[]
    for p in sorted(folder.glob('maintenance-*-completed.json')):
        entry=validate_receipt(folder,p,server)
        if entry is not None: receipts.append(entry)
    latest={}
    for _,run,selected in sorted(receipts,key=lambda x:(x[0],x[1])):
        for seed in selected: latest[seed['name']]=(seed['signature'],run)
    result=dict(current); result['selected']=[];result['already_executed']=[]
    for seed in current['selected']:
        prior=latest.get(seed['name'])
        if prior and prior[0]==seed['signature']:
            result['already_executed'].append({'name':seed['name'],'signature':seed['signature'],'run_id':prior[1]})
        else: result['selected'].append(seed)
    return result


if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--repo',required=True,type=Path);p.add_argument('--history-dir',type=Path);p.add_argument('--server');p.add_argument('--verify-receipt',type=Path);p.add_argument('--free-plan-qualification',action='store_true');p.add_argument('--record-free-receipt',type=Path);p.add_argument('--scan-free-receipts',action='store_true');a=p.parse_args()
    try:
        require(bool(a.history_dir)==bool(a.server),'History directory and server must be paired')
        require(sum(bool(x) for x in (a.verify_receipt,a.free_plan_qualification,a.record_free_receipt,a.scan_free_receipts)) <= 1, 'Choose one planner operation')
        if a.free_plan_qualification:
            print(json.dumps(free_plan_qualification(a.repo.resolve(strict=True)),ensure_ascii=True,separators=(',',':'))); sys.exit(0)
        if a.record_free_receipt or a.scan_free_receipts:
            require(a.history_dir is not None and re.fullmatch('[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}',a.server), 'Free plan history and server required')
            folder = a.history_dir.absolute(); qualification = free_plan_qualification(a.repo.resolve(strict=True))
            if a.record_free_receipt:
                evidence = free_plan_evidence(folder,a.record_free_receipt,a.server)
                require(evidence['sources'] == qualification['sources'], 'Free plan sources differ from qualified sources')
                target = folder / ('free-plan-'+evidence['run_id']+'.json')
                if target.exists(): require(free_record(target) == evidence, 'Existing free plan receipt differs')
                else:
                    with target.open('x',encoding='utf-8',newline='\n') as stream:
                        json.dump(evidence,stream,ensure_ascii=True,sort_keys=True,separators=(',',':')); stream.write('\n'); stream.flush(); os.fsync(stream.fileno())
                require(free_record(target) == evidence, 'Free plan receipt verification failed')
                print('[PASS] FREE_PLAN_RECEIPT_VERIFIED'); sys.exit(0)
            print(json.dumps(scan_free_plan_receipts(folder,a.server,qualification),ensure_ascii=True,separators=(',',':'))); sys.exit(0)
        if a.verify_receipt:
            require(a.history_dir is not None and a.verify_receipt.absolute().parent==a.history_dir.absolute(),'Receipt must belong to DEV history directory')
            require(validate_receipt(a.history_dir.absolute(),a.verify_receipt.absolute(),a.server) is not None,'No observed additive receipt')
            print('[PASS] A7_LIVE_RECEIPT_VERIFIED')
            sys.exit(0)
        current=plan(a.repo.resolve(strict=True))
        if a.history_dir: current=pending_plan(current,a.history_dir.absolute(),a.server)
        print(json.dumps(current,ensure_ascii=True,separators=(',',':')))
    except (OSError,ValueError,KeyError,TypeError,AttributeError) as e: print('A7 refused: '+str(e),file=sys.stderr);sys.exit(2)
