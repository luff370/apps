-- -------------------------------------------------------------
-- TablePlus 6.3.2(586)
--
-- https://tableplus.com/
--
-- Database: apps
-- Generation Time: 2026-11-24 00:43:48.3300
-- -------------------------------------------------------------


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;


DROP TABLE IF EXISTS `migrations`;
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=153 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES
(1, '2014_10_12_000000_create_users_table', 1),
(2, '2014_10_12_100000_create_password_reset_tokens_table', 1),
(3, '2019_08_19_000000_create_failed_jobs_table', 1),
(4, '2019_12_14_000001_create_personal_access_tokens_table', 1),
(5, '2024_02_14_133327_create_member_products_table', 2),
(6, '2024_02_16_003130_add_fields_to_app_arguments_table', 3),
(7, '2024_02_17_045015_create_article_content_table', 4),
(8, '2024_02_17_090215_create_article_ai_creation_table', 5),
(9, '2024_02_17_092200_create_article_ai_dialogue_table', 5),
(10, '2024_02_18_032647_create_ai_task_logs_table', 6),
(11, '2024_02_21_013645_create_user_feedback_table', 7),
(12, '2024_03_08_013543_create_merchants_table', 8),
(13, '2024_03_18_005534_create_app_advertisement_table', 9),
(14, '2024_04_22_012658_create_traffic_violation_content_table', 10),
(15, '2024_04_22_071930_create_application_withdrawal_table', 11),
(16, '2024_06_16_114826_create_tasks_table', 12),
(17, '2024_06_16_114844_create_task_logs_table', 12),
(18, '2024_09_05_005902_add_fields_to_apps_table', 13),
(19, '2024_09_05_173957_add_device_token_to_users_table', 13),
(20, '2024_09_06_002531_create_user_notice_table', 14),
(21, '2024_09_10_154155_create_transfer_orders_table', 15),
(22, '2024_09_12_122324_create_user_statistics_table', 16),
(23, '2024_09_12_192731_add_fields_to_apps_table', 16),
(26, '2024_09_14_201823_add_fields_to_article_table', 17),
(27, '2024_09_14_201955_create_article_course_table', 17),
(28, '2024_09_25_230209_add_ad_switch_to_system_apps_table', 18),
(29, '2024_09_28_152428_add_fields_to_user_withdrawal_table', 19),
(30, '2024_09_28_201917_add_remark_to_users_table', 19),
(31, '2024_09_28_234644_add_auto_transfer_switch_to_system_apps_table', 19),
(33, '2024_09_30_045618_add_score_to_article_table', 20),
(34, '2024_10_07_005424_add_fields_to_member_orders_table', 21),
(35, '2024_10_07_005525_add_fields_to_subscription_orders_table', 21),
(36, '2024_10_07_231510_create_favorites_table', 22),
(37, '2024_10_18_142156_add_fields_to_subscription_orders_table', 23),
(38, '2024_10_21_014619_add_fields_to_member_orders_table', 23),
(39, '2024_10_21_135236_add_fields_to_subscription_orders_table', 23),
(40, '2024_10_23_003403_add_fields_to_subscription_logs_table', 24),
(41, '2024_10_24_222104_create_device_tokens_table', 25),
(42, '2024_10_25_155244_add_fields_to_user_notice_table', 26),
(45, '2024_10_31_225452_add_field_to_traffic_violation_content_table', 27),
(46, '2024_10_31_231611_add_field_to_app_versions_table', 28),
(47, '2024_11_06_140031_add_fields_to_system_config_table', 29),
(48, '2024_11_07_132609_create_app_config_table', 29),
(49, '2024_11_19_154308_add_fields_to_system_config_tab_table', 29),
(50, '2024_11_24_125122_create_user_whitelist_table', 29),
(51, '2024_11_26_222315_create_user_whitelist_log_table', 29),
(52, '2024_12_02_155801_add_device_to_users_table', 30),
(53, '2024_12_07_145554_create_traffic_signs_table', 31),
(54, '2024_12_09_153938_add_source_type_to_user_whitelist_log_table', 32),
(55, '2024_12_20_121853_create_food_additives_table', 33),
(56, '2025_01_02_024816_add_app_id_to_user_feedback_table', 33),
(57, '2025_01_09_155908_add_status_to_user_whitelist_table', 34),
(58, '2025_01_13_132832_add_fields_to_user_whitelist_table', 35),
(59, '2025_02_11_001056_add_source_device_to_user_whitelist_table', 36),
(60, '2025_02_13_021853_create_user_access_log_table', 37),
(61, '2025_02_18_015104_add_field_to_user_feedback_table', 38),
(62, '2025_02_25_012517_rename_and_modify_column_in_system_payments_table', 38),
(63, '2025_03_02_145214_add_field_to_member_orders_table', 39),
(64, '2025_03_20_144449_add_field_to_user_access_log_table', 40),
(65, '2025_03_27_190702_add_field_to_article_table', 41),
(66, '2025_03_30_185122_add_field_to_article_table', 42),
(67, '2025_04_06_200138_add_field_to_article_table', 43),
(68, '2025_04_06_220447_create_ai_images_table', 43),
(69, '2025_04_07_231822_add_field_to_article_table', 44),
(70, '2025_05_26_004541_add_field_to_member_orders_table', 45),
(71, '2025_06_16_013054_add_filed_to_users_table', 46),
(72, '2025_06_30_223034_add_new_fields_to_apps_table', 47),
(73, '2025_08_07_155044_create_ad_access_logs_table', 48),
(74, '2025_09_17_014324_add_field_to_member_products_table', 48),
(75, '2025_10_19_013751_create_user_amount_change_log', 49),
(76, '2025_10_21_011858_add_field_to_user_withdrawal_table', 49),
(77, '2025_11_02_122555_add_field_to_merchants_table', 49),
(78, '2025_11_06_220321_add_new_fields_to_users_table', 50),
(79, '2026_04_26_213238_modify_fields_for_merchant_table', 51),
(80, '2026_04_27_175244_add_field_to_merchants_table', 52),
(81, '2026_05_05_120000_create_app_api_obfuscation_profiles_table', 52),
(82, '2026_05_05_120100_create_app_api_interfaces_table', 52),
(83, '2026_05_05_130000_create_system_api_interfaces_table', 52),
(84, '2026_05_05_130100_create_app_api_obfuscation_aliases_table', 52),
(85, '2026_05_27_154418_add_fields_to_ad_access_logs_table', 53),
(86, '2026_05_27_181000_add_sort_to_app_payments_table', 53),
(87, '2026_06_03_202406_add_fields_to_user_whitelist_log_table', 54),
(88, '2026_06_08_181652_modify_os_length_in_users_and_user_access_log_tables', 55),
(89, '2026_06_25_000001_create_app_ad_revenue_daily_table', 56),
(90, '2026_07_03_000001_add_template_fields_to_merchants_table', 56),
(91, '2026_07_03_000002_create_app_version_plans_table', 56),
(92, '2026_07_03_000003_create_app_version_plan_tasks_table', 56),
(93, '2026_07_07_170310_add_product_snapshot_to_member_orders_table', 57),
(94, '2026_07_17_000001_add_api_and_image_domains_to_merchants_table', 58),
(95, '2026_07_17_000001_add_unique_index_to_app_config_table', 59),
(96, '2026_07_19_000001_add_origin_params_to_app_api_obfuscation_aliases_table', 59),
(97, '2026_07_19_000001_add_refund_fields_to_member_orders_table', 59),
(98, '2026_07_19_000002_update_app_config_unique_index_to_app_channel_key', 59),
(99, '2026_08_08_000001_create_risk_probe_logs_table', 60),
(100, '2026_08_08_000001_create_user_behavior_reports_table', 60),
(102, '2026_08_24_180004_create_user_profile_table', 61),
(103, '2026_08_25_090500_add_user_archive_menu', 62),
(104, '2026_08_25_093500_create_app_domain_table', 62),
(105, '2026_08_25_093510_add_app_domain_menu', 62),
(106, '2026_08_25_094700_change_app_domain_expire_at_to_date', 62),
(107, '2026_08_30_160000_add_market_channel_to_user_statistics_table', 63),
(108, '2026_08_30_175400_create_user_uuids_and_add_new_uuid_count', 63),
(109, '2026_08_30_181700_add_user_statistics_menu', 63),
(110, '2026_09_03_151100_add_status_to_app_versions_table', 64),
(111, '2026_09_04_000001_add_image_path_alias_to_api_obfuscation_profiles_table', 65),
(112, '2026_09_09_000001_add_umeng_stats_fields_to_system_apps_table', 65),
(113, '2026_09_11_113000_add_icp_fields_to_app_domain_table', 65),
(114, '2026_09_11_120000_add_api_domain_to_app_api_obfuscation_profiles_table', 65),
(115, '2026_09_13_172600_add_reg_time_app_id_index_to_users_table', 66),
(116, '2026_09_14_185200_change_user_profile_unique_to_uuid_app_id', 67),
(117, '2026_09_17_172000_add_save_to_archive_to_user_profile', 68),
(118, '2026_09_20_141500_create_user_deletion_requests_table', 69),
(119, '2026_09_20_154800_add_user_deletion_request_menu', 70),
(120, '2026_09_21_000001_create_risk_lists_table', 71),
(121, '2026_09_30_000001_add_risk_probe_logs_status_client_ip_id_index', 72),
(122, '2026_09_30_000002_add_risk_probe_logs_device_identity', 73),
(123, '2026_09_30_000003_add_risk_probe_logs_farm_index', 74),
(124, '2026_09_30_000004_widen_risk_probe_logs_farm_index', 74),
(125, '2026_09_30_000005_add_risk_probe_logs_device_snapshot_index', 75),
(126, '2026_09_30_000006_add_compliance_mode_to_risk_probe_farm_index', 75),
(127, '2026_10_01_161500_drop_user_profile_uuid_app_id_unique', 76),
(128, '2026_10_07_000001_create_app_notices_table', 77),
(129, '2026_10_07_120000_add_user_profile_api_interfaces', 78),
(130, '2026_10_07_173700_create_app_pay_contacts_table', 79),
(131, '2026_10_07_180500_share_pay_contacts_across_apps', 79),
(132, '2026_10_08_140000_create_tianji_chat_tables', 80),
(133, '2026_10_08_160000_add_tianji_chat_api_interfaces', 80),
(134, '2026_10_11_080000_create_tianji_agents', 81),
(135, '2026_10_11_120000_add_agent_key_to_tianji_chat_sessions', 81),
(136, '2026_10_11_160000_add_agent_inputs_and_ziwei_agent', 81),
(137, '2026_10_11_190000_drop_session_target_columns_and_refresh_agent_api', 82),
(138, '2026_10_11_200000_rename_tianji_tables_to_agent', 83),
(139, '2026_10_11_210000_rename_agents_to_ai_agents', 84),
(140, '2026_10_20_180000_add_version_filters_for_recharge_user_stats', 85),
(141, '2026_10_28_120000_create_risk_ledger_tables', 86),
(142, '2026_10_28_120100_add_risk_ledger_menus', 86),
(143, '2026_10_29_210000_add_risk_admin_query_indexes', 86),
(144, '2026_10_29_220000_change_version_plan_task_dates_to_datetime', 87),
(145, '2026_10_30_120000_create_app_config_change_logs_table', 88),
(146, '2026_10_30_160000_complete_risk_integration', 88),
(147, '2026_10_30_170000_isolate_historical_risk_scopes', 88),
(148, '2026_10_30_180000_async_risk_activity_projection', 88),
(149, '2026_11_13_000001_update_version_plan_statuses', 89),
(150, '2026_11_13_000002_add_priority_to_app_version_plans', 89),
(151, '2026_11_16_120000_add_device_context_to_user_feedback_table', 90),
(152, '2026_11_19_160000_add_risk_review_stages', 91);


/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;