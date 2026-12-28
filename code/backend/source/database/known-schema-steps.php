<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

// Derived from the canonical SQL: expected touched table after each statement.
return array (
  '0.2.0' =>
  array (
    'checksum_sha256' => '285c1854629d820ec9f039c9c251725ee40ea5e327741c908ad71b96190421b6',
    'statements' =>
    array (
      0 =>
      array (
        'table' => 'rate_limit_buckets',
        'fingerprint' => '7ed5f34fdfc67ea13f09a20910d480d4871e78ced5535981be4219ce79ba2430',
      ),
      1 =>
      array (
        'table' => 'rate_limit_events',
        'fingerprint' => '55f416a05085b5bcd66fd1882c20b00b515193474d7004562b8cc64144ed948d',
      ),
      2 =>
      array (
        'table' => 'users',
        'fingerprint' => '6336a2fc96ac0efb67fe0994f4380c2cf980183b5554a5d3b79156682c7f95fb',
      ),
      3 =>
      array (
        'table' => 'apn_data_releases',
        'fingerprint' => '8797713ef43b4c07a797b1c907e7e6bdaa2f65324a3856793e5172ecd6f38d23',
      ),
      4 =>
      array (
        'table' => 'device_types',
        'fingerprint' => 'f1d7c771e7d9562296156287f4b9d155761c4a7e629faff7ce23ed6082745944',
      ),
      5 =>
      array (
        'table' => 'firmware_releases',
        'fingerprint' => '6e8de4065c3f55d8b7bad61718853acc9431dbb7d5328148e3c6c54335a61c6a',
      ),
      6 =>
      array (
        'table' => 'user_email_change_tokens',
        'fingerprint' => '615512da42f8e0743ae03645df450f2949ce1428963b6114b24af826767a65f0',
      ),
      7 =>
      array (
        'table' => 'user_email_verification_tokens',
        'fingerprint' => '97324b8d0e0444d144d70de14df9c21b12ead0bb5dd5ce4f7ef3823b0e76c2f8',
      ),
      8 =>
      array (
        'table' => 'user_legal_consents',
        'fingerprint' => 'cede1d56ec126341db5be6a28448d8534e18892a5c62ff5c213a9bb686b99aff',
      ),
      9 =>
      array (
        'table' => 'user_password_reset_tokens',
        'fingerprint' => '138663971eabf397f824ed6611e95f6940b19905d5344392facb5b65678c7971',
      ),
      10 =>
      array (
        'table' => 'user_roles',
        'fingerprint' => 'e247f2ad4b7b7e3d4c0f7ceab5dda32c950c4504bc139a962e14cb37ae75d3d6',
      ),
      11 =>
      array (
        'table' => 'user_sessions',
        'fingerprint' => '27c1fb1f8b4784c60ed8b44f1f1dd1cde92230d3b66bf8fae9ad66fd7f46bd54',
      ),
      12 =>
      array (
        'table' => 'activities',
        'fingerprint' => '4a67bf06b133897ebcff7bad0e93987cdd2649ea7519d60c08cb7d25e8d77765',
      ),
      13 =>
      array (
        'table' => 'activity_positions',
        'fingerprint' => '23fd5c84198afeef2f1810e50416990edbdd9543c0baee41b8926f70bbf568fe',
      ),
      14 =>
      array (
        'table' => 'device_access_grants',
        'fingerprint' => '140f649ea9e3fab545acac262e843f94fd249bdbffbd7991b758e95caf779f32',
      ),
      15 =>
      array (
        'table' => 'device_apn_data_state',
        'fingerprint' => 'aa202cd5720d4f7203eaa700455ff33e00831b9dbc88ff2c90122b0f900a2058',
      ),
      16 =>
      array (
        'table' => 'device_commands',
        'fingerprint' => '9786a6fc1f6ac534a74b95c40059f916c4bc164c4baae7ca209dcff0ba425702',
      ),
      17 =>
      array (
        'table' => 'apn_data_assignments',
        'fingerprint' => '691e2389ff38be77a7bf5fb28010868d4e95e548f721ae943885cb1a7cb87512',
      ),
      18 =>
      array (
        'table' => 'device_debug_configuration',
        'fingerprint' => 'eda64adde33871eb5d7c106068406eab2c825fcad29f6cab633a756991c3b04d',
      ),
      19 =>
      array (
        'table' => 'device_firmware_state',
        'fingerprint' => 'c16fd831372f9428268cb23591c5ff33849f22fd4c1314bc10598f90a3244de9',
      ),
      20 =>
      array (
        'table' => 'device_hardware_state',
        'fingerprint' => 'bb4ad216553617f43ce46cc541547b118b840bad449d5cb335bc2ac61434dd15',
      ),
      21 =>
      array (
        'table' => 'device_share_links',
        'fingerprint' => '4651b0879b878cec22f65888cbd575dacc854c0d7c2effcc40f73ba4b5fff298',
      ),
      22 =>
      array (
        'table' => 'device_telemetry_module_overrides',
        'fingerprint' => 'd2b6d22765c7addc59815829424f3a0b9e8271137633ecc32843a9a9eaa12a33',
      ),
      23 =>
      array (
        'table' => 'device_tokens',
        'fingerprint' => 'f9396b04d4d5490e8b30d991384c1b82f2e58915447f785c7304193754834720',
      ),
      24 =>
      array (
        'table' => 'devices',
        'fingerprint' => '7856f61a4c47b50e635715c28a1385b7ca6245b6496a9a6a3a76f6a1c560a8e5',
      ),
      25 =>
      array (
        'table' => 'firmware_update_assignments',
        'fingerprint' => '5c2712d7f8fda068cf0ecb80ecf8bc20854704dc380cfaed16de8e696fe3b225',
      ),
      26 =>
      array (
        'table' => 'positions',
        'fingerprint' => 'eed6ee0701e0515c9b39003d702c7f0253ea58f10bc50afc02c469af99a9a6b8',
      ),
      27 =>
      array (
        'table' => 'position_conflicts',
        'fingerprint' => '0cbbc65d881dba8d3b42a714efa86a7ea9881d6215a194df633572442d9f0b2d',
      ),
      28 =>
      array (
        'table' => 'tracking_recompute_jobs',
        'fingerprint' => 'f7f1ee5597485ad5370322e503ce90f687035bbb298b2e118ab6d699d2e80dee',
      ),
      29 =>
      array (
        'table' => 'motion_events',
        'fingerprint' => '8153411798671ff245b7fa97750af11c7b1cc463e76ac70d189076d99e7d787c',
      ),
      30 =>
      array (
        'table' => 'tracking_adjustment_inputs',
        'fingerprint' => '4156b73a1a5854fff074bfc3daf29bd51263c814f1f82095eb1f41a530142aa0',
      ),
      31 =>
      array (
        'table' => 'tracking_adjustment_members',
        'fingerprint' => '07969db6a614d9cbca86717dbbfc2b0d3d44e63458d9a2cfc2a9920a930f9096',
      ),
      32 =>
      array (
        'table' => 'tracking_adjustment_sources',
        'fingerprint' => '662523bd4fba53b2cff9a39378553672f1fadc716c45d1d55a9e99d436b6004e',
      ),
      33 =>
      array (
        'table' => 'tracking_motion_checkpoints',
        'fingerprint' => '1bfe3715909675f05f19a1738d8585fe8fb1f976ce165b428bd39033e545011b',
      ),
      34 =>
      array (
        'table' => 'tracks',
        'fingerprint' => '64509b16d9b426c67b59056d41a49dd04a4547d14ea85e0dbe3e3241e1c9f806',
      ),
      35 =>
      array (
        'table' => 'track_adjustments',
        'fingerprint' => 'bb746a4a9b16a94b1912f0b2a6c4df9207dbd3b4321185320e7a2ea333f543f5',
      ),
      36 =>
      array (
        'table' => 'track_positions',
        'fingerprint' => '72554b533475025a6cceb312768db535387c2488dfcb515895dd31c4f55a5d7c',
      ),
      37 =>
      array (
        'table' => 'tracking_device_progress',
        'fingerprint' => 'b420de7ef213867d008a4b82eb11db9a54c8b04c9ccf65d18b40e10fc8105f92',
      ),
      38 =>
      array (
        'table' => 'activities',
        'fingerprint' => 'e60769c8f584ee08e9eafceb73ee3fa1261735f5e916b13d5f193c3b5e3ca1e4',
      ),
      39 =>
      array (
        'table' => 'activity_positions',
        'fingerprint' => 'a3af3c05cd16e46ebd7721932c7c1cdddd9364fb3e55f2dfd3f86907c7eb2018',
      ),
      40 =>
      array (
        'table' => 'device_access_grants',
        'fingerprint' => 'ee0a7c0b69ac1526d97df0c79febbcbff695d43cdefd08107bac1a2fc04d6faf',
      ),
      41 =>
      array (
        'table' => 'device_apn_data_state',
        'fingerprint' => 'e6fa49189cae43633ec4d69395040337b18ef87477538128e6c087d7d7841c77',
      ),
      42 =>
      array (
        'table' => 'device_commands',
        'fingerprint' => '13477d303e64ef0ef6219a5e57bc61fa6341337da0649e514393cf39efe7808a',
      ),
      43 =>
      array (
        'table' => 'apn_data_assignments',
        'fingerprint' => '0fc8d49629d968bdaf0a9a3c7a6e0b37af6d12977f7180d8367e4343362ed530',
      ),
      44 =>
      array (
        'table' => 'device_debug_configuration',
        'fingerprint' => '0e9a592b7855def0ca227e3b980e6f4e7029d4b14ab6b48a6b6ea8563ff3c9da',
      ),
      45 =>
      array (
        'table' => 'device_firmware_state',
        'fingerprint' => 'f2b90effe69f76a8ad2e060a4e7219e74dc7dcb5ffa79db9fd896163d834440a',
      ),
      46 =>
      array (
        'table' => 'device_hardware_state',
        'fingerprint' => '500fb30e973862a0fd3c6494fb513ba339f434b6590c1111388320af260b9c00',
      ),
      47 =>
      array (
        'table' => 'device_share_links',
        'fingerprint' => '04bfd35d593b0b314faac0aba39e79c71f99f5313ff2ac5a9bd83d59149789e2',
      ),
      48 =>
      array (
        'table' => 'device_telemetry_module_overrides',
        'fingerprint' => 'ea3e1850ed9086955fe018b3e7720e7d451fad2b6e883f89458f7e0395b2458d',
      ),
      49 =>
      array (
        'table' => 'device_tokens',
        'fingerprint' => '3ed4ef1b6c2d3e54d9e97f844042bc1c70f467c52f30ed410674581c126c5b6c',
      ),
      50 =>
      array (
        'table' => 'devices',
        'fingerprint' => '9ebff40bc77fe31faae70e560f03269afb17ebb29f2fea2ee8ea93aa92593c03',
      ),
    ),
  ),
  '0.2.1' =>
  array (
    'checksum_sha256' => 'a6fc3397c4e8a7ea6c15ffe08278da95e24dcd1acc3a351b3efba51e64d47130',
    'statements' =>
    array (
      0 =>
      array (
        'table' => 'device_track_configuration',
        'fingerprint' => '28cbc481dd80bc87cbfaf0555b1193e83f9a3a5f76c91e43f08e0b24286c9809',
      ),
    ),
  ),
);
