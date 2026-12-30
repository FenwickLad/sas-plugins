<?php
/**
 * One-time clean-up of leftover must-use files from the ChatGPT build of the eBay auto lister
 * (one-off helpers that could re-run against live eBay listings, plus retired/backup copies).
 * A file is deleted only if its SHA-256 matches the copy taken on 30 Dec 2026, so nothing else
 * in mu-plugins can be touched. Runs once, for an administrator, and records the result.
 * A full copy of mu-plugins is kept by Marc (Downloads\\archive).
 */
if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_init', function () {
    if (get_option('sas_mu_cleanup_20261230') || !current_user_can('manage_options') || !defined('WPMU_PLUGIN_DIR')) {
        return;
    }
    $files = array(
        'sas-ebay-create-offer-361.php' => '26faf05d097ba1b49c1d44ec6b92dba59c955f6573e9c4bd3a7e697843001795',
        'sas-ebay-debug-product-361.php' => 'bca20d7f817998e1d1e38baf8f814a06be4e513c917e8bcb81fafc188d1ba6ed',
        'sas-ebay-run-product-test.php' => '9080dccfd203ca330e079bff82a8cf0a281506635d4464a4f9d80ee105533768',
        'sas-ebay-create-location.php' => 'e42c028a10f5848817b8a3bf01aeb848bec9d11f5018cfa86acf519e4f9b1e7a',
        'sas-ebay-create-default-policies.php' => 'fc06ac2c172dac6142f9f3be8a3d29b71c1f0b690bf1522caf0fce87aead70e2',
        'sas-ebay-optin-business-policies.php' => '5f833a8021aa68a206460cec5704c8eb8901acad93e04b65fe1f1ad8e8a9632b',
        'sas-ebay-modernise-old-listings.php' => '983cd46502b5b0f5a0d6296e4280b25c13fba33eca4a5226b2b8ba59f8bfa65a',
        'sas-ebay-modernise-inverter.php' => 'f4be03abeefab26e1ef4c18abc4773e191e4f419e61084b167044fe495a521fa',
        'sas-ebay-modernise-inverter-clean.php' => '32e594e9a5f7e2f9eff1703067edfb4359a95cf39c2f010ea7b99f53d34415f8',
        'sas-ebay-verify-modernisation.php' => '8d69d95b7f423894fe53d4895b35ab4c041e89fcd8f270bcc11fac25e75a11be',
        'sas-ebay-inspect-focused-helper.php' => '32bc4da39655387c19eb99c1e50796aed21b92b403c24d3e67f6fb42603053cc',
        'sas-ebay-inspect-listings-helper.php' => '790d5b9eecc5c8dd7f3bda989ea3685e1e6758062ffa02f1980fd16d70147d58',
        'sas-ebay-list-active-helper.php' => '77ebaa0a2e24e01525124af82a663004bd73dc4b40b8e60932f3bc6703b0b3fa',
        'sas-ebay-connector-cron-helpers.php' => '59b2e19599f190d949e3323adcd7459d9ef8a69e379e2c7f0fd28b97dfc93e5c',
        'sas-intake-api-test-helper.php' => '6714b6804da86e2339edcd09c3f60e217263e27c67b935847d89057c74dfd182',
        'sas-build-reall-connector.php' => '0e015b4b8838c646da2d3189e5e557f05a8f8e3f8be7809d41026dc0133d4691',
        'sas-export-reall-openapi.php' => 'ac1a13e5ecaf903e94a1d5dd4728e7c10df8fea1f7f4fb14f707ff05bcf5e733',
        'sas-export-reall-schema-from-live.php' => 'e829df837dcc058f0b7ea3b71b129a5f8d5239bd57e24736cbe7b1e8840449ee',
        'sas-extract-reall-openapi-method.php' => 'c50809949284fef82fcbe045113298f0945b8dcfc85224b607e86deb442ec0c5',
        'sas-inspect-reall-namespace.php' => '0633db7f7e1dbe104a616638a5163a63e4f03e81f9cc9b48eb75fa4e7ce5f6ca',
        'sas-inspect-reall-schema.php' => '963ac006c24a749d47ae18e66d8381761758e4a899db0a0aba108bba5e5e3dba',
        'sas-claude-engine-local-probe.php' => '881805107b7d43174e1cf12fc5c8174c9f5b79fc657fb8d0755e922349e013b4',
        '000-sas-retire-product-scout.php.sas-ai-backup-20261014-220659' => '07cc7cb260d144fe9682af8f76108ed7a9398b6b8f6fead4e1be81cebba89860',
        'sas-amazon-100-campaign-chunk-verifier.php.retired' => '3f34c44a1fabf6bc05b6a4fe34d5748200f8dc514e1c450ac5f2459c680d442c',
        'sas-amazon-100-campaign-deal-feeder.php.retired' => 'b3a584e2cd5fed5f5e2e0cbcf121f5742e1e0e5ea7c514fb1be13afce6d30b4c',
        'sas-amazon-100-campaign-uk-bulk-feed.php.retired' => '5a8454996ee85e997c88fb36e3bd5d0ed528793ac19e9c0ba336b28f89052ef9',
        'sas-amazon-100-product-campaign-starter.php.retired' => 'deb200eeb907996ccbe047d1b7d257eb93c98e1d1b34f90dc8cddb523de5bca7',
        'sas-amazon-100-product-campaign.php.retired' => '33ac27e23999e58ece3c76cfc60429045bb9b2aece7f29f71169aceda84d61fb',
        'sas-amazon-arbitrage-indexed-fallback.php.retired' => '0dc3a57a923796327fae66d444de8c3d744aac598bb3a7240500e0d7ae5424a8',
        'sas-amazon-arbitrage-pricing-controls.php.retired' => '00a8fd4925122f40c2e5dabf027c9bfe9f2fb0b30d1a939772de99e323b1d564',
        'sas-amazon-arbitrage-two-stage.php.retired' => '4737cc0c250f7344b205bc8c933d85361f01e28d88b3e8f98e3b39596562a466',
        'sas-amazon-broad-arbitrage-scout.php.retired' => 'a3d132c04a58cc9c380144a5b669df1f534714babee331128667c37b17214e70',
        'sas-amazon-business-index-scout.php.retired' => 'dcca13330337da3614451518c6734403ce51e1375fe89ad0c106992406029659',
        'sas-amazon-deep-discount-scout.php.retired' => 'e5680ee2447c9dd3489a70efad50ceb899df1bb481f0b1e46ec4eb1608645550',
        'sas-amazon-ebay-gap-scout.php.retired' => '8c51e932d59442e05f2c4076e076549dc88e97cc5a1c60d8ca1a062bd0a43688',
        'sas-amazon-ebay-gap-scout.php.sas-ai-backup-20261012-232953' => 'de3da0d805f6ad110634a6cdfa0ea62c3fd54577d945c620df91d868de40a2d5',
        'sas-amazon-international-arbitrage-safe.php.retired' => '2eedf646442aec6b104477958a2bb7ddb767ca1ebb9c5f26304c72741edf3dfc',
        'sas-amazon-public-search-scout.php.retired' => 'bfe8e3ef2bd2f779fe852d5dd4797d2e159c2ee365cc9b81348c93254ca04a69',
        'sas-amazon-targeted-arbitrage-wave.php.retired' => '571d81eacfefeb10e1b90b9f44fc48a22f327ad1435fe60694b6df2a162e4da3',
        'sas-amazon-targeted-wave-chunked.php.retired' => '4eabcc807f1151f801ee33b7779d470a7c8bc8069ad0966c92c967484136d205',
        'sas-amazon-targeted-wave-starter.php.retired' => 'a2a3b3da8a9425a4735cc2525f46770795f5e4dda13ca0cb9d0cbd4175636e39',
        'sas-category-atlas-100.php.retired' => '3a38e6a0fc0a9eacf50e7a729330965f1778a69c416255cc4bee1d194aea93fa',
        'sas-category-intelligence.php.retired' => 'fbbbcf13672e415c7bc232852efa3c8a880481eddfe8d32d988e8515530821b9',
        'sas-claude-pro-engine-bridge.php.sas-ai-backup-20261011-083953' => '6b2d9bb0c28bc5a33f03021e3a97d981368cf4511b8eedeea1831ba652327c6e',
        'sas-claude-product-scout-review-runner.php.retired' => '9815ef24f0325f6c7c0b6930d6b5e9fe8e6072ebe8ec12b7c5698585a40d311b',
        'sas-connector-source-diagnostics.php.sas-ai-backup-20261013-195531' => '63ec4ff10790a1e79fda00adaa16c64ad2e943961cb0b002f2f33ae0a379024c',
        'sas-connector-source-diagnostics.php.sas-ai-backup-20261013-195546' => '10d80a815ed0395cfd8fd8c1539b915da0987e5ed20d3d44793e1215aaef632c',
        'sas-desertcart-arbitrage.php.retired' => 'b8956a1ac900ce8cf6eb2e16aff533349d27c4f08f82433219c1e8e851574430',
        'sas-onbuy-viable-product-scanner.php.retired' => 'b09d8cf7833d67438b9b944dec0374b53906bb2d99d1ee631ba2c1bdfc59ca38',
        'sas-product-scout-ai.php.retired' => '2bfcbf4e855e3eac34031dd1cbb457e0a29dda6601498d01391962a7a7671541',
        'sas-product-scout-ai.php.sas-ai-backup-20260911-234546' => 'daeebbc8863c4bde15e9a9af1f9e910425bfe4f925514f972b40a58c7580bb94',
        'sas-product-scout-ai.php.sas-ai-backup-20260912-120938' => '280927befdf078b04cba08b0afad7734e6bdc6207b36250d7c4761c8ccf9b3b4',
        'sas-product-scout-async-runner.php.retired' => '49c2f34f02eba2b6408e5f2a9b03555cfed89c420437ce76c9b0b56a9f35c1de',
        'sas-product-scout-breadth-optimizer.php.disabled' => 'f006ec658e1610cb644948db5dc8a426563e78916923eea55f86731d946fd227',
        'sas-product-scout-breadth-optimizer.php.retired' => 'f07e87058d16c3ae5f805ff63fc6e2168f092d1c4d3bb233c6e3ca670de3ac2c',
        'sas-product-scout-breadth-optimizer.php.sas-ai-backup-20260912-170117' => '557ddf7ce37a52ca1bd290b310ff05a453d41472b3d10107ce260b6d6d10db7f',
        'sas-product-scout-cleanup.php.retired' => '0f2f4c1164a472d38bf78f5ae9616e6da87c80232c0fc63174a9e4efb2bdd4dc',
        'sas-product-scout-commercial-fallback-enrichment.php.retired' => 'c9a713c45cfd5f5e4522aed0c197e6a2dff251b8ba57b8cc0340430603c7dda9',
        'sas-product-scout-commercial-verifier.php.retired' => 'd70676e71749ba4cca3d647cd4bbaf9b23ee0dfe4a6cfa3f16f1577aaa5991a8',
        'sas-product-scout-commercial-verifier.php.sas-ai-backup-20261011-085722' => '4a4a3387cc1411e66b18fa2ee0cf6622297793f1718008d607297ed8c3b48a81',
        'sas-product-scout-commercial-verifier.php.sas-ai-backup-20261012-222333' => '1899895e4e77aeabf6eea3dc3aeaea1421049837a811e3b682805c1ea11f8e60',
        'sas-product-scout-cost-router.php.retired' => '4435368d47dcf0fd0c5e9656910028dc49d1bb2904c9af11cba1c5104255f498',
        'sas-product-scout-ebay-browse-manual.php.retired' => 'd41da3aa044d7366c2239d843889bc298e5de5d4b38f36daf902b5d653a2f20f',
        'sas-product-scout-ebay-browse-verifier.php.retired' => 'a9c578ad5ea7bf2147fa191095eb74604a10b4f0e799a0e0a994af772e6a93d5',
        'sas-product-scout-ebay-browse-verifier.php.sas-ai-backup-20261012-225343' => '8c552f1a2ebe370abb25823d0b01e60f93fae23d927b7a0640f1431d935ca692',
        'sas-product-scout-ebay-browse-verifier.php.sas-ai-backup-20261013-092040' => 'ae8c2b2239deab1b44486db02544c7025400857b07c1539a0a892fd26957180c',
        'sas-product-scout-ebay-commercial-finalizer.php.retired' => '8eeeb43be70dbeafb048dc735d1c770ff7370318e4931e28e47925c2eb0697d4',
        'sas-product-scout-ebay-critical-qualifiers.php.retired' => 'ec051de24c325943eaae391cf7252dd8bfdda619cb724b0cfad7fcc6ae1eccb1',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261012-225450' => '180196139ad615a9778197565da4671860fb7f687e3815a137d68729f4e49933',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261012-233525' => 'c6b3fde6b002f28504b845f213d45b74494aeb14b637bbdd4c9123a51aa3866e',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-084835' => '5f3a39d813acb825f1a198f88241eb9abad3273691c2823b268bc766544bef04',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-085226' => '4af8338dc3fb5bde6430d43c6bd129fdb1f99cc36fcd24c8170ae74456751cdc',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-091626' => 'fc3a0f686006b7ac0836453ba3aded1e53a39453d928fc5056f4f55541d024f1',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-091839' => 'a933d17d46b82b9897112be7c6801f06be2155168fe57fbdc6d8b56ded25318b',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-092155' => '62305c513834a8144b8e39fe711d279d613e6b78a4ceb037d4f4ce6b6cdd298f',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-180107' => '903131195b0c27f6af3c271b21d7008a12f120a22ca4fa634c152813076fa8c2',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-181655' => '57f5642908016c2a54de31b34b63c95f08544bde05c198cae2409575077f7f9d',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-184028' => 'b3b1370e99d7d6aa8f1f662467e505ee909d4c9058bce5b285a952b99c04dc9e',
        'sas-product-scout-ebay-critical-qualifiers.php.sas-ai-backup-20261013-184145' => 'fea3460880f13ed3281d5ddd6ef026688b347797fa7f552a24179adefcce8f24',
        'sas-product-scout-fast-starter.php.retired' => 'e7fc03c9d55f3872db5db4b8fe3f905d99838d190113304df1fad11cfe788ce2',
        'sas-product-scout-fast-starter.php.sas-ai-backup-20261012-222601' => '64208d18aa1a218147711b5c4cfe34bd49f36ed6ceb0317c6ab07b77d93377b9',
        'sas-product-scout-listing-builder.php.retired' => 'e4952b91881023ac8b0a41bf3d139aede71cf8b75bf7493286a09ddb7418f337',
        'sas-product-scout-multi-supplier.php.retired' => 'fe0c85a331a718f4dd1355f2b5ad737381fba895629e62a14aa76e180beec4a2',
        'sas-product-scout-multi-supplier.php.sas-ai-backup-20261012-182648' => '9bc770d7e4a5ee0c0b53d7484f7769f087e89d73bf66aac9122268158ecb566d',
        'sas-product-scout-multi-supplier.php.sas-ai-backup-20261012-193426' => '0622656a0e9eedaeb2defe922c37a3ec2428ff55df10b08ff94d5ad6f4a8bf73',
        'sas-product-scout-one-category-deep.php.retired' => 'f3aa8beaa8c1f9daf7bde9a38715d4b1590cc9a9cc8ce5738d46c0cb3ca48cfb',
        'sas-product-scout-openai-credit-guard.php.retired' => 'aa52b08dd76399bad709bebcf41e1a3e1eac85d3ddf5b1b3fca0527d27feb8a6',
        'sas-product-scout-openai-diagnostics.php.retired' => '1fbe5cdfa7c66725e742e22bfe4c33e6d4e72f166c7810c2883267cae3b368bc',
        'sas-product-scout-output-budget.php.retired' => '512e24d5e91f5a17934ab40bb584e6717b1677c31415e0d9aed95a8203d81ddf',
        'sas-product-scout-output-budget.php.sas-ai-backup-20261012-190350' => '0345c84f12fe342189461306cf877d79c23fcadc7ae12ace26d2f244c5614786',
        'sas-product-scout-rejection-cleanup.php.retired' => '9d124341f5da430fafc216fa169cc9fa4227141c05d278764c725083997b1752',
        'sas-product-scout-safety-gates.php.retired' => 'ed15eb3a33cc9582b5f4d688bf6be40d97eb1984c2425bd464d36d98e6db50f7',
        'sas-product-scout-safety-gates.php.sas-ai-backup-20261011-085748' => '9203ac9e020d3ecbc10e1bfe7e2dcf38f1f7360c8b2bfae46e015adcc3c4c456',
        'sas-product-scout-sourcing-priority.php.retired' => '195123717c97bc62da36add293a5177e84a1307c7ebbd43515e212632b03975c',
        'sas-product-scout-supplier-enrichment.php.retired' => '172e402a097c0de3a5ab71ccef97972a5ae15c50035660826a00bf91a67558de',
        'sas-product-scout-supplier-enrichment.php.sas-ai-backup-20261012-223421' => 'd76c38d7042080a557ea9189fd8c01dfef1c65875ae30b35eae85a9104894002',
        'sas-product-scout-supplier-type-normalizer.php.retired' => 'fb8220b409a7980cafeb368ceeafe93016a4e42b2e41d66ed354a838b268f838',
        'sas-product-scout-supplier-type-normalizer.php.sas-ai-backup-20261012-192942' => '3045176e3be183746510e3a09f67f0fea9e6f5e4d030caf71140f2dcef139e12',
        'sas-product-scout-supplier-walker.php.retired' => '653bba60a1d99dc9877cafceeed28f71015f1a88d9536998a183b4db3b9ef4bc',
        'sas-product-scout-truncated-json-salvage.php.retired' => '1f8c1163ed4767497f7982bef44887830442637f916e0bd04aefa83c7bb080dd',
        'sas-product-scout.php.retired' => '39beb9a0d9f208b38b8ee50d5a5b94e0515f1cfc7a2dca28191176e80ab7084e',
        'sas-scout-freshness-gate.php.retired' => '1e77f1dd18197b3cb64c35e083a557c38e0273490fe4a66056d16d32121db782',
        'sas-sourcing-evidence-workbench.php.retired' => '64d2dc5827d9593427dff43d8d90b6dac677391b198244349b8273e0e369b721',
        'sas-stock-price-monitor.php.retired' => '32bc052bbee1d0fff4702e80e8499f76b63cd05dfff9c3a07ea36f28720b94ea',
        'sas-stock-purchase-marketplace-catalogue.php.retired' => 'cca7d37f64b0513de80b05b6af142ced6491f23b68ba0ea9b2378e23e20c1fbc',
        'sas-stock-purchase-marketplace-catalogue.php.sas-backup-20261013200022' => 'db15f3488b6708035b94714110500d2a498d4f13056b917cb9292caec0dd83db',
        'sas-stock-purchase-readiness-audit.php.retired' => 'd9af9b6d07b5bd8a740636ba3968e97b8bf87d93f902a0939d947fb7b760630f',
        'sas-stock-purchase-url-validation-guard.php.retired' => '0745c8c61728297499245fa4597044cdb510c6c98d491effc0a2924d32b43b15',
        'sas-supplier-evidence-adapters.php.retired' => '17328639c2ac3eaabb305ee3878daf4ed084ab260a170fa542bcb0ee17a5e911',
        'sas-supplier-feed-adapters.php.retired' => '98a73105ef346a9c73cec95e4e8d23e1d8310fe8d60b2c82ce60cfef71afd5fc',
        'sas-supplier-feed-mapping-ui.php.retired' => '2ef145e3253fb85dcb365ea9523fdcc22753add922d2bee8c3da69f6f47ab436',
        'sas-supplier-linking.php.retired' => 'ad49b6d86987b8876c1679c8670ce1b652c47f3c4c901dcdaa30e7908ffc44cc',
        'sas-supplier-live-evidence-adapter-bridge.php.retired' => '94f3f1c82a00634733aed924c108f95e0fd8aeaddf8bcbb62009e000220ebd89',
        'sas-supplier-live-evidence-gate.php.retired' => '82ee222db3d389cdd8d0641ffb8cec2ad2283caa81b9da53a62b4ec707879e6f',
        'sas-supplier-live-evidence.php.sas-ai-backup-20261012-222232' => '4f2356e3952ef54f8717e97aa3a8177186bfe82516f34e29b7e8be5c3fdab582',
        'sas-supplier-manager.php.retired' => '612026735adbcc99773a358362c3bd7d0174ebd30201aca99e78f135ec963297',
        'sas-supplier-purchase-queue.php.retired' => '093466ab4220216d99c92ef5bc53f03c6186add313a69f40b94aa900fc26c18f',
        'sas-trend-intelligence-async.php.retired' => 'cf8f41e5dbdaf74041ced8bf8ca6dd4fb7ed9ac5adcf622bc5889402b792fc31',
        'sas-trend-intelligence.php.retired' => 'a03af72ee5e0ad1fe86fac45d3c2cf551ba9b597af268271eb9b635a0275e6f9',
    );
    $done = array('deleted' => array(), 'skipped_changed' => array(), 'missing' => array(), 'failed' => array(), 'time' => current_time('mysql'));
    foreach ($files as $name => $sha) {
        $path = WPMU_PLUGIN_DIR . '/' . $name;
        if (strpos($name, '/') !== false || !is_file($path)) { $done['missing'][] = $name; continue; }
        if (!hash_equals($sha, (string) hash_file('sha256', $path))) { $done['skipped_changed'][] = $name; continue; }
        if (@unlink($path)) { $done['deleted'][] = $name; } else { $done['failed'][] = $name; }
    }
    update_option('sas_mu_cleanup_20261230', $done, false);
    if (function_exists('sas_upd_log')) {
        sas_upd_log('mu-plugins clean-up: ' . count($done['deleted']) . ' deleted, ' . count($done['skipped_changed']) . ' changed (kept), ' . count($done['missing']) . ' missing, ' . count($done['failed']) . ' failed.');
    }
});
