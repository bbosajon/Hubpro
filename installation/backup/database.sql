-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: localhost:8889
-- Generation Time: Nov 25, 2026 at 03:19 AM
-- Server version: 5.7.44
-- PHP Version: 8.3.14

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `install`
--

-- --------------------------------------------------------

--
-- Table structure for table `addon_settings`
--

CREATE TABLE `addon_settings` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `key_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `live_values` longtext COLLATE utf8mb4_unicode_ci,
  `test_values` longtext COLLATE utf8mb4_unicode_ci,
  `settings_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mode` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'live',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `additional_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `addon_settings`
--

INSERT INTO `addon_settings` (`id`, `key_name`, `live_values`, `test_values`, `settings_type`, `mode`, `is_active`, `created_at`, `updated_at`, `additional_data`) VALUES
('070c6bbd-d777-11ed-96f4-0c7a158e4469', 'twilio', '{\"gateway\":\"twilio\",\"mode\":\"live\",\"status\":\"0\",\"sid\":\"data\",\"messaging_service_sid\":\"data\",\"token\":\"data\",\"from\":\"data\",\"otp_template\":\"data\"}', '{\"gateway\":\"twilio\",\"mode\":\"live\",\"status\":\"0\",\"sid\":\"data\",\"messaging_service_sid\":\"data\",\"token\":\"data\",\"from\":\"data\",\"otp_template\":\"data\"}', 'sms_config', 'live', 0, NULL, '2023-08-12 07:01:29', NULL),
('070c766c-d777-11ed-96f4-0c7a158e4469', '2factor', '{\"gateway\":\"2factor\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"data\",\"otp_template\":\"OTP1\"}', '{\"gateway\":\"2factor\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"data\",\"otp_template\":\"OTP1\"}', 'sms_config', 'live', 0, NULL, '2026-11-25 03:19:07', NULL),
('0d8a9308-d6a5-11ed-962c-0c7a158e4469', 'mercadopago', '{\"gateway\":\"mercadopago\",\"mode\":\"live\",\"status\":0,\"access_token\":\"\",\"public_key\":\"\"}', '{\"gateway\":\"mercadopago\",\"mode\":\"live\",\"status\":0,\"access_token\":\"\",\"public_key\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-27 11:57:11', '{\"gateway_title\":\"Mercadopago\",\"gateway_image\":null}'),
('0d8a9e49-d6a5-11ed-962c-0c7a158e4469', 'liqpay', '{\"gateway\":\"liqpay\",\"mode\":\"live\",\"status\":0,\"private_key\":\"\",\"public_key\":\"\"}', '{\"gateway\":\"liqpay\",\"mode\":\"live\",\"status\":0,\"private_key\":\"\",\"public_key\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:32:31', '{\"gateway_title\":\"Liqpay\",\"gateway_image\":null}'),
('101befdf-d44b-11ed-8564-0c7a158e4469', 'paypal', '{\"gateway\":\"paypal\",\"mode\":\"live\",\"status\":\"0\",\"client_id\":\"\",\"client_secret\":\"\"}', '{\"gateway\":\"paypal\",\"mode\":\"live\",\"status\":\"0\",\"client_id\":\"\",\"client_secret\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 03:41:32', '{\"gateway_title\":\"Paypal\",\"gateway_image\":null}'),
('133d9647-cabb-11ed-8fec-0c7a158e4469', 'hyper_pay', '{\"gateway\":\"hyper_pay\",\"mode\":\"test\",\"status\":\"0\",\"entity_id\":\"data\",\"access_code\":\"data\"}', '{\"gateway\":\"hyper_pay\",\"mode\":\"test\",\"status\":\"0\",\"entity_id\":\"data\",\"access_code\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:32:42', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('1821029f-d776-11ed-96f4-0c7a158e4469', 'msg91', '{\"gateway\":\"msg91\",\"mode\":\"live\",\"status\":\"0\",\"template_id\":\"data\",\"auth_key\":\"data\"}', '{\"gateway\":\"msg91\",\"mode\":\"live\",\"status\":\"0\",\"template_id\":\"data\",\"auth_key\":\"data\"}', 'sms_config', 'live', 0, NULL, '2023-08-12 07:01:48', NULL),
('18210f2b-d776-11ed-96f4-0c7a158e4469', 'nexmo', '{\"gateway\":\"nexmo\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"\",\"api_secret\":\"\",\"token\":\"\",\"from\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"nexmo\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"\",\"api_secret\":\"\",\"token\":\"\",\"from\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, '2023-04-10 02:14:44', NULL),
('18fbb21f-d6ad-11ed-962c-0c7a158e4469', 'foloosi', '{\"gateway\":\"foloosi\",\"mode\":\"test\",\"status\":\"0\",\"merchant_key\":\"data\"}', '{\"gateway\":\"foloosi\",\"mode\":\"test\",\"status\":\"0\",\"merchant_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:34:33', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('2767d142-d6a1-11ed-962c-0c7a158e4469', 'paytm', '{\"gateway\":\"paytm\",\"mode\":\"live\",\"status\":0,\"merchant_key\":\"\",\"merchant_id\":\"\",\"merchant_website_link\":\"\"}', '{\"gateway\":\"paytm\",\"mode\":\"live\",\"status\":0,\"merchant_key\":\"\",\"merchant_id\":\"\",\"merchant_website_link\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-22 06:30:55', '{\"gateway_title\":\"Paytm\",\"gateway_image\":null}'),
('3201d2e6-c937-11ed-a424-0c7a158e4469', 'amazon_pay', '{\"gateway\":\"amazon_pay\",\"mode\":\"test\",\"status\":\"0\",\"pass_phrase\":\"data\",\"access_code\":\"data\",\"merchant_identifier\":\"data\"}', '{\"gateway\":\"amazon_pay\",\"mode\":\"test\",\"status\":\"0\",\"pass_phrase\":\"data\",\"access_code\":\"data\",\"merchant_identifier\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:36:07', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('33a90207-7315-4bfe-a9af-d16049cc0b7c', 'cashfree', '\"{\\\"gateway\\\":\\\"cashfree\\\",\\\"mode\\\":\\\"test\\\",\\\"status\\\":0,\\\"client_id\\\":\\\"\\\",\\\"client_secret\\\":\\\"\\\"}\"', '\"{\\\"gateway\\\":\\\"cashfree\\\",\\\"mode\\\":\\\"test\\\",\\\"status\\\":0,\\\"client_id\\\":\\\"\\\",\\\"client_secret\\\":\\\"\\\"}\"', 'payment_config', 'test', 0, '2024-12-21 06:51:28', '2024-12-21 06:51:28', NULL),
('4593b25c-d6a1-11ed-962c-0c7a158e4469', 'paytabs', '{\"gateway\":\"paytabs\",\"mode\":\"live\",\"status\":0,\"profile_id\":\"\",\"server_key\":\"\",\"base_url\":\"https:\\/\\/secure-egypt.paytabs.com\\/\"}', '{\"gateway\":\"paytabs\",\"mode\":\"live\",\"status\":0,\"profile_id\":\"\",\"server_key\":\"\",\"base_url\":\"https:\\/\\/secure-egypt.paytabs.com\\/\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:34:51', '{\"gateway_title\":\"Paytabs\",\"gateway_image\":null}'),
('4e9b8dfb-e7d1-11ed-a559-0c7a158e4469', 'bkash', '{\"gateway\":\"bkash\",\"mode\":\"live\",\"status\":\"0\",\"app_key\":\"\",\"app_secret\":\"\",\"username\":\"\",\"password\":\"\"}', '{\"gateway\":\"bkash\",\"mode\":\"live\",\"status\":\"0\",\"app_key\":\"\",\"app_secret\":\"\",\"username\":\"\",\"password\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:39:42', '{\"gateway_title\":\"Bkash\",\"gateway_image\":null}'),
('544a24a4-c872-11ed-ac7a-0c7a158e4469', 'fatoorah', '{\"gateway\":\"fatoorah\",\"mode\":\"test\",\"status\":\"0\",\"api_key\":\"data\"}', '{\"gateway\":\"fatoorah\",\"mode\":\"test\",\"status\":\"0\",\"api_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:36:24', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('58c1bc8a-d6ac-11ed-962c-0c7a158e4469', 'ccavenue', '{\"gateway\":\"ccavenue\",\"mode\":\"test\",\"status\":\"0\",\"merchant_id\":\"data\",\"working_key\":\"data\",\"access_code\":\"data\"}', '{\"gateway\":\"ccavenue\",\"mode\":\"test\",\"status\":\"0\",\"merchant_id\":\"data\",\"working_key\":\"data\",\"access_code\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 03:42:38', '{\"gateway_title\":null,\"gateway_image\":\"2023-04-13-643783f01d386.png\"}'),
('5e2d2ef9-d6ab-11ed-962c-0c7a158e4469', 'thawani', '{\"gateway\":\"thawani\",\"mode\":\"test\",\"status\":\"0\",\"public_key\":\"data\",\"private_key\":\"data\"}', '{\"gateway\":\"thawani\",\"mode\":\"test\",\"status\":\"0\",\"public_key\":\"data\",\"private_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:50:40', '{\"gateway_title\":null,\"gateway_image\":\"2023-04-13-64378f9856f29.png\"}'),
('60cc83cc-d5b9-11ed-b56f-0c7a158e4469', 'sixcash', '{\"gateway\":\"sixcash\",\"mode\":\"test\",\"status\":\"0\",\"public_key\":\"data\",\"secret_key\":\"data\",\"merchant_number\":\"data\",\"base_url\":\"data\"}', '{\"gateway\":\"sixcash\",\"mode\":\"test\",\"status\":\"0\",\"public_key\":\"data\",\"secret_key\":\"data\",\"merchant_number\":\"data\",\"base_url\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:16:17', '{\"gateway_title\":null,\"gateway_image\":\"2023-04-12-6436774e77ff9.png\"}'),
('68579846-d8e8-11ed-8249-0c7a158e4469', 'alphanet_sms', '{\"gateway\":\"alphanet_sms\",\"mode\":\"live\",\"status\":0,\"api_key\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"alphanet_sms\",\"mode\":\"live\",\"status\":0,\"api_key\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('6857a2e8-d8e8-11ed-8249-0c7a158e4469', 'sms_to', '{\"gateway\":\"sms_to\",\"mode\":\"live\",\"status\":0,\"api_key\":\"\",\"sender_id\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"sms_to\",\"mode\":\"live\",\"status\":0,\"api_key\":\"\",\"sender_id\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('74c30c00-d6a6-11ed-962c-0c7a158e4469', 'hubtel', '{\"gateway\":\"hubtel\",\"mode\":\"test\",\"status\":\"0\",\"account_number\":\"data\",\"api_id\":\"data\",\"api_key\":\"data\"}', '{\"gateway\":\"hubtel\",\"mode\":\"test\",\"status\":\"0\",\"account_number\":\"data\",\"api_id\":\"data\",\"api_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:37:43', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('74e46b0a-d6aa-11ed-962c-0c7a158e4469', 'tap', '{\"gateway\":\"tap\",\"mode\":\"test\",\"status\":\"0\",\"secret_key\":\"data\"}', '{\"gateway\":\"tap\",\"mode\":\"test\",\"status\":\"0\",\"secret_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:50:09', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('761ca96c-d1eb-11ed-87ca-0c7a158e4469', 'swish', '{\"gateway\":\"swish\",\"mode\":\"test\",\"status\":\"0\",\"number\":\"data\"}', '{\"gateway\":\"swish\",\"mode\":\"test\",\"status\":\"0\",\"number\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:17:02', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('7b1c3c5f-d2bd-11ed-b485-0c7a158e4469', 'payfast', '{\"gateway\":\"payfast\",\"mode\":\"test\",\"status\":\"0\",\"merchant_id\":\"data\",\"secured_key\":\"data\"}', '{\"gateway\":\"payfast\",\"mode\":\"test\",\"status\":\"0\",\"merchant_id\":\"data\",\"secured_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:18:13', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('8592417b-d1d1-11ed-a984-0c7a158e4469', 'esewa', '{\"gateway\":\"esewa\",\"mode\":\"test\",\"status\":\"0\",\"merchantCode\":\"data\"}', '{\"gateway\":\"esewa\",\"mode\":\"test\",\"status\":\"0\",\"merchantCode\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:17:38', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('888e7b84-27b3-497d-a5ef-cd69d65a798e', 'instamojo', '\"{\\\"gateway\\\":\\\"instamojo\\\",\\\"mode\\\":\\\"test\\\",\\\"status\\\":\\\"0\\\",\\\"client_id\\\":\\\"\\\",\\\"client_secret\\\":\\\"\\\"}\"', '\"{\\\"gateway\\\":\\\"instamojo\\\",\\\"mode\\\":\\\"test\\\",\\\"status\\\":\\\"0\\\",\\\"client_id\\\":\\\"\\\",\\\"client_secret\\\":\\\"\\\"}\"', 'payment_config', 'test', 0, '2024-12-21 06:51:28', '2024-12-21 06:51:28', NULL),
('9162a1dc-cdf1-11ed-affe-0c7a158e4469', 'viva_wallet', '{\"gateway\":\"viva_wallet\",\"mode\":\"test\",\"status\":\"0\",\"client_id\": \"\",\"client_secret\": \"\", \"source_code\":\"\"}\n', '{\"gateway\":\"viva_wallet\",\"mode\":\"test\",\"status\":\"0\",\"client_id\": \"\",\"client_secret\": \"\", \"source_code\":\"\"}\n', 'payment_config', 'test', 0, NULL, NULL, NULL),
('998ccc62-d6a0-11ed-962c-0c7a158e4469', 'stripe', '{\"gateway\":\"stripe\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":null,\"published_key\":null}', '{\"gateway\":\"stripe\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":null,\"published_key\":null}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:18:55', '{\"gateway_title\":\"Stripe\",\"gateway_image\":null}'),
('a3313755-c95d-11ed-b1db-0c7a158e4469', 'iyzi_pay', '{\"gateway\":\"iyzi_pay\",\"mode\":\"test\",\"status\":\"0\",\"api_key\":\"data\",\"secret_key\":\"data\",\"base_url\":\"data\"}', '{\"gateway\":\"iyzi_pay\",\"mode\":\"test\",\"status\":\"0\",\"api_key\":\"data\",\"secret_key\":\"data\",\"base_url\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:20:02', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('a76c8993-d299-11ed-b485-0c7a158e4469', 'momo', '{\"gateway\":\"momo\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"data\",\"api_user\":\"data\",\"subscription_key\":\"data\"}', '{\"gateway\":\"momo\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"data\",\"api_user\":\"data\",\"subscription_key\":\"data\"}', 'payment_config', 'live', 0, NULL, '2023-08-30 04:19:28', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('a8608119-cc76-11ed-9bca-0c7a158e4469', 'moncash', '{\"gateway\":\"moncash\",\"mode\":\"test\",\"status\":\"0\",\"client_id\":\"data\",\"secret_key\":\"data\"}', '{\"gateway\":\"moncash\",\"mode\":\"test\",\"status\":\"0\",\"client_id\":\"data\",\"secret_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:47:34', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('ad5af1c1-d6a2-11ed-962c-0c7a158e4469', 'razor_pay', '{\"gateway\":\"razor_pay\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":null,\"api_secret\":null}', '{\"gateway\":\"razor_pay\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":null,\"api_secret\":null}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:47:00', '{\"gateway_title\":\"Razor pay\",\"gateway_image\":null}'),
('ad5b02a0-d6a2-11ed-962c-0c7a158e4469', 'senang_pay', '{\"gateway\":\"senang_pay\",\"mode\":\"live\",\"status\":\"0\",\"callback_url\":null,\"secret_key\":null,\"merchant_id\":null}', '{\"gateway\":\"senang_pay\",\"mode\":\"live\",\"status\":\"0\",\"callback_url\":null,\"secret_key\":null,\"merchant_id\":null}', 'payment_config', 'test', 0, NULL, '2023-08-27 09:58:57', '{\"gateway_title\":\"Senang pay\",\"gateway_image\":null}'),
('b043c880-874b-4ee7-b945-b19e3bb2cabc', 'phonepe', '\"{\\\"gateway\\\":\\\"phonepe\\\",\\\"mode\\\":\\\"test\\\",\\\"status\\\":0,\\\"merchant_id\\\":\\\"\\\",\\\"salt_Key\\\":\\\"\\\",\\\"salt_index\\\":\\\"\\\"}\"', '\"{\\\"gateway\\\":\\\"phonepe\\\",\\\"mode\\\":\\\"test\\\",\\\"status\\\":0,\\\"merchant_id\\\":\\\"\\\",\\\"salt_Key\\\":\\\"\\\",\\\"salt_index\\\":\\\"\\\"}\"', 'payment_config', 'test', 0, '2024-12-21 06:51:28', '2024-12-21 06:51:28', NULL),
('b6c333f6-d8e9-11ed-8249-0c7a158e4469', 'akandit_sms', '{\"gateway\":\"akandit_sms\",\"mode\":\"live\",\"status\":0,\"username\":\"\",\"password\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"akandit_sms\",\"mode\":\"live\",\"status\":0,\"username\":\"\",\"password\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('b6c33c87-d8e9-11ed-8249-0c7a158e4469', 'global_sms', '{\"gateway\":\"global_sms\",\"mode\":\"live\",\"status\":0,\"user_name\":\"\",\"password\":\"\",\"from\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"global_sms\",\"mode\":\"live\",\"status\":0,\"user_name\":\"\",\"password\":\"\",\"from\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('b8992bd4-d6a0-11ed-962c-0c7a158e4469', 'paymob_accept', '{\"gateway\":\"paymob_accept\",\"mode\":\"live\",\"status\":\"0\",\"integration_id\":\"\",\"hmac\":\"\",\"supported_country\":\"\",\"public_key\":\"\",\"secret_key\":\"\"}', '{\"gateway\":\"paymob_accept\",\"mode\":\"live\",\"status\":\"0\",\"integration_id\":\"\",\"hmac\":\"\",\"supported_country\":\"\",\"public_key\":\"\",\"secret_key\":\"\"}', 'payment_config', 'test', 0, NULL, '2026-11-25 03:19:07', '{\"gateway_title\":\"Paymob accept\",\"gateway_image\":null}'),
('c41c0dcd-d119-11ed-9f67-0c7a158e4469', 'maxicash', '{\"gateway\":\"maxicash\",\"mode\":\"test\",\"status\":\"0\",\"merchantId\":\"data\",\"merchantPassword\":\"data\"}', '{\"gateway\":\"maxicash\",\"mode\":\"test\",\"status\":\"0\",\"merchantId\":\"data\",\"merchantPassword\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:49:15', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('c9249d17-cd60-11ed-b879-0c7a158e4469', 'pvit', '{\"gateway\":\"pvit\",\"mode\":\"test\",\"status\":\"0\",\"mc_tel_merchant\": \"\",\"access_token\": \"\", \"mc_merchant_code\": \"\"}', '{\"gateway\":\"pvit\",\"mode\":\"test\",\"status\":\"0\",\"mc_tel_merchant\": \"\",\"access_token\": \"\", \"mc_merchant_code\": \"\"}', 'payment_config', 'test', 0, NULL, NULL, NULL),
('cb0081ce-d775-11ed-96f4-0c7a158e4469', 'releans', '{\"gateway\":\"releans\",\"mode\":\"live\",\"status\":0,\"api_key\":\"\",\"from\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"releans\",\"mode\":\"live\",\"status\":0,\"api_key\":\"\",\"from\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, '2023-04-10 02:14:44', NULL),
('d4f3f5f1-d6a0-11ed-962c-0c7a158e4469', 'flutterwave', '{\"gateway\":\"flutterwave\",\"mode\":\"live\",\"status\":0,\"secret_key\":\"\",\"public_key\":\"\",\"hash\":\"\"}', '{\"gateway\":\"flutterwave\",\"mode\":\"live\",\"status\":0,\"secret_key\":\"\",\"public_key\":\"\",\"hash\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:41:03', '{\"gateway_title\":\"Flutterwave\",\"gateway_image\":null}'),
('d822f1a5-c864-11ed-ac7a-0c7a158e4469', 'paystack', '{\"gateway\":\"paystack\",\"mode\":\"live\",\"status\":\"0\",\"callback_url\":\"https:\\/\\/api.paystack.co\",\"public_key\":null,\"secret_key\":null,\"merchant_email\":null}', '{\"gateway\":\"paystack\",\"mode\":\"live\",\"status\":\"0\",\"callback_url\":\"https:\\/\\/api.paystack.co\",\"public_key\":null,\"secret_key\":null,\"merchant_email\":null}', 'payment_config', 'test', 0, NULL, '2023-08-30 04:20:45', '{\"gateway_title\":\"Paystack\",\"gateway_image\":null}'),
('daec8d59-c893-11ed-ac7a-0c7a158e4469', 'xendit', '{\"gateway\":\"xendit\",\"mode\":\"test\",\"status\":\"0\",\"api_key\":\"data\"}', '{\"gateway\":\"xendit\",\"mode\":\"test\",\"status\":\"0\",\"api_key\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:35:46', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('dc0f5fc9-d6a5-11ed-962c-0c7a158e4469', 'worldpay', '{\"gateway\":\"worldpay\",\"mode\":\"test\",\"status\":\"0\",\"OrgUnitId\":\"data\",\"jwt_issuer\":\"data\",\"mac\":\"data\",\"merchantCode\":\"data\",\"xml_password\":\"data\"}', '{\"gateway\":\"worldpay\",\"mode\":\"test\",\"status\":\"0\",\"OrgUnitId\":\"data\",\"jwt_issuer\":\"data\",\"mac\":\"data\",\"merchantCode\":\"data\",\"xml_password\":\"data\"}', 'payment_config', 'test', 0, NULL, '2023-08-12 06:35:26', '{\"gateway_title\":null,\"gateway_image\":\"\"}'),
('e0450278-d8eb-11ed-8249-0c7a158e4469', 'signal_wire', '{\"gateway\":\"signal_wire\",\"mode\":\"live\",\"status\":0,\"project_id\":\"\",\"token\":\"\",\"space_url\":\"\",\"from\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"signal_wire\",\"mode\":\"live\",\"status\":0,\"project_id\":\"\",\"token\":\"\",\"space_url\":\"\",\"from\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('e0450b40-d8eb-11ed-8249-0c7a158e4469', 'paradox', '{\"gateway\":\"paradox\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"\",\"sender_id\":\"\"}', '{\"gateway\":\"paradox\",\"mode\":\"live\",\"status\":\"0\",\"api_key\":\"\",\"sender_id\":\"\"}', 'sms_config', 'live', 0, NULL, '2023-09-10 01:14:01', NULL),
('ea346efe-cdda-11ed-affe-0c7a158e4469', 'ssl_commerz', '{\"gateway\":\"ssl_commerz\",\"mode\":\"live\",\"status\":\"0\",\"store_id\":\"\",\"store_password\":\"\"}', '{\"gateway\":\"ssl_commerz\",\"mode\":\"live\",\"status\":\"0\",\"store_id\":\"\",\"store_password\":\"\"}', 'payment_config', 'test', 0, NULL, '2023-08-30 03:43:49', '{\"gateway_title\":\"Ssl commerz\",\"gateway_image\":null}'),
('eed88336-d8ec-11ed-8249-0c7a158e4469', 'hubtel', '{\"gateway\":\"hubtel\",\"mode\":\"live\",\"status\":0,\"sender_id\":\"\",\"client_id\":\"\",\"client_secret\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"hubtel\",\"mode\":\"live\",\"status\":0,\"sender_id\":\"\",\"client_id\":\"\",\"client_secret\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('f149c546-d8ea-11ed-8249-0c7a158e4469', 'viatech', '{\"gateway\":\"viatech\",\"mode\":\"live\",\"status\":0,\"api_url\":\"\",\"api_key\":\"\",\"sender_id\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"viatech\",\"mode\":\"live\",\"status\":0,\"api_url\":\"\",\"api_key\":\"\",\"sender_id\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL),
('f149cd9c-d8ea-11ed-8249-0c7a158e4469', '019_sms', '{\"gateway\":\"019_sms\",\"mode\":\"live\",\"status\":0,\"password\":\"\",\"username\":\"\",\"username_for_token\":\"\",\"sender\":\"\",\"otp_template\":\"\"}', '{\"gateway\":\"019_sms\",\"mode\":\"live\",\"status\":0,\"password\":\"\",\"username\":\"\",\"username_for_token\":\"\",\"sender\":\"\",\"otp_template\":\"\"}', 'sms_config', 'live', 0, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `add_fund_bonus_categories`
--

CREATE TABLE `add_fund_bonus_categories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `bonus_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bonus_amount` decimal(30,12) NOT NULL,
  `min_add_money_amount` decimal(30,12) NOT NULL,
  `max_bonus_amount` decimal(30,12) DEFAULT NULL,
  `start_date_time` datetime DEFAULT NULL,
  `end_date_time` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admins`
--

CREATE TABLE `admins` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(25) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `admin_role_id` bigint(20) NOT NULL DEFAULT '2',
  `image` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'def.png',
  `identify_image` text COLLATE utf8mb4_unicode_ci,
  `identify_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `identify_number` int(11) DEFAULT NULL,
  `email` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_roles`
--

CREATE TABLE `admin_roles` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `module_access` text COLLATE utf8mb4_unicode_ci,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `admin_roles`
--

INSERT INTO `admin_roles` (`id`, `name`, `module_access`, `status`, `created_at`, `updated_at`) VALUES
(1, 'Master Admin', NULL, 1, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `advanced_search_records`
--

CREATE TABLE `advanced_search_records` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `record_type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `record_id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'common',
  `seller_id` bigint(20) UNSIGNED DEFAULT NULL,
  `title` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `search_text` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `reference` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `shared_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` not in ('products','orders','reviews','customers','refund_requests','auction_entry_fee_payments','wallet_transactions')),`search_text`,NULL)) STORED,
  `products_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'products'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED,
  `orders_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'orders'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED,
  `reviews_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'reviews'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED,
  `customers_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'customers'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED,
  `refund_requests_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'refund_requests'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED,
  `auction_entry_fee_payments_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'auction_entry_fee_payments'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED,
  `wallet_transactions_text` text COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`record_type` = 'wallet_transactions'),concat(`search_text`,if(isnull(`seller_id`),'',concat(' zzs',`seller_id`))),NULL)) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `advanced_search_records`
--

INSERT INTO `advanced_search_records` (`id`, `record_type`, `record_id`, `business_module`, `seller_id`, `title`, `search_text`, `reference`, `updated_at`) VALUES
(1, 'admin_pages', 3728805292, 'auction', NULL, 'Auction Announcement', 'auction announcement', 'admin/auction/announcement', '2026-11-25 03:19:08'),
(2, 'admin_pages', 2801475502, 'auction', NULL, 'Auction Announcement Setup', 'auction announcement setup', 'admin/auction/announcement', '2026-11-25 03:19:08'),
(3, 'admin_pages', 152670697, 'auction', NULL, 'Brand Add', 'brand add', 'admin/auction/brand/add-new', '2026-11-25 03:19:08'),
(4, 'admin_pages', 288221940, 'auction', NULL, 'Auction Brand Setup', 'auction brand setup', 'admin/auction/brand/add-new', '2026-11-25 03:19:08'),
(5, 'admin_pages', 1706220985, 'auction', NULL, 'Auction Brand List', 'auction brand list', 'admin/auction/brand/list', '2026-11-25 03:19:08'),
(6, 'admin_pages', 2178223880, 'auction', NULL, 'Auction Brand Setup', 'auction brand setup', 'admin/auction/brand/list', '2026-11-25 03:19:08'),
(7, 'admin_pages', 2727679187, 'auction', NULL, 'Brand', 'brand', 'admin/auction/brand/list', '2026-11-25 03:19:08'),
(8, 'admin_pages', 1331338384, 'auction', NULL, 'Meta title and description', 'meta title and description', 'admin/auction/brand/list', '2026-11-25 03:19:08'),
(9, 'admin_pages', 427610751, 'auction', NULL, 'No meta title set.', 'no meta title set.', 'admin/auction/brand/list', '2026-11-25 03:19:08'),
(10, 'admin_pages', 1754652998, 'auction', NULL, 'Add Brand', 'add brand', 'admin/auction/brand/list', '2026-11-25 03:19:08'),
(11, 'admin_pages', 1195801182, 'auction', NULL, 'Auction_Category', 'auction_category auction category', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(12, 'admin_pages', 2742161470, 'auction', NULL, 'Auction_Category_Setup', 'auction_category_setup auction category setup', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(13, 'admin_pages', 2635072945, 'auction', NULL, 'category_List', 'category_list category list', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(14, 'admin_pages', 365115140, 'auction', NULL, 'Add_Category', 'add_category add category', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(15, 'admin_pages', 2881483776, 'auction', NULL, 'Click_to_upload', 'click_to_upload click to upload', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(16, 'admin_pages', 170949088, 'auction', NULL, 'or_drag_and_drop', 'or_drag_and_drop or drag and drop', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(17, 'admin_pages', 2020123296, 'auction', NULL, 'Meta_Data_Setup', 'meta_data_setup meta data setup', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(18, 'admin_pages', 561418220, 'auction', NULL, 'Category', 'category', 'admin/auction/category/view', '2026-11-25 03:19:08'),
(19, 'admin_pages', 2620481057, 'auction', NULL, 'Auction Dashboard', 'auction dashboard', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(20, 'admin_pages', 2845576000, 'auction', NULL, 'Welcome', 'welcome', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(21, 'admin_pages', 238625098, 'auction', NULL, 'Business Analytics', 'business analytics', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(22, 'admin_pages', 2068395594, 'auction', NULL, 'Live Auctions', 'live auctions', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(23, 'admin_pages', 3345370780, 'auction', NULL, 'Auction Lifecycle', 'auction lifecycle', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(24, 'admin_pages', 2155485514, 'auction', NULL, 'Sales & Revenue', 'sales & revenue', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(25, 'admin_pages', 3098456101, 'auction', NULL, 'Revenue Metrics', 'revenue metrics', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(26, 'admin_pages', 3669020308, 'auction', NULL, 'Bid Activity', 'bid activity', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(27, 'admin_pages', 4275921819, 'auction', NULL, 'Auction Participants', 'auction participants', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(28, 'admin_pages', 3683180854, 'auction', NULL, 'Auction Outcomes', 'auction outcomes', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(29, 'admin_pages', 393018040, 'auction', NULL, 'Auction Source', 'auction source', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(30, 'admin_pages', 218716189, 'auction', NULL, 'Top Sellers', 'top sellers', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(31, 'admin_pages', 969504855, 'auction', NULL, 'Action Required', 'action required', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(32, 'admin_pages', 918670212, 'auction', NULL, 'Finance Overview', 'finance overview', 'admin/auction/dashboard', '2026-11-25 03:19:08'),
(33, 'admin_pages', 1887024174, 'auction', NULL, 'Denial note', 'denial note', 'admin/auction/entry-fee-payments/offline', '2026-11-25 03:19:08'),
(34, 'admin_pages', 661118785, 'auction', NULL, 'Verify', 'verify', 'admin/auction/entry-fee-payments/offline', '2026-11-25 03:19:08'),
(35, 'admin_pages', 2754890677, 'auction', NULL, 'Entry fee', 'entry fee', 'admin/auction/entry-fee-payments/offline', '2026-11-25 03:19:08'),
(36, 'admin_pages', 4074221635, 'auction', NULL, 'Digital Payments', 'digital payments', 'admin/auction/entry-fee-payments/offline', '2026-11-25 03:19:08'),
(37, 'admin_pages', 2180921624, 'auction', NULL, 'Offline Payments', 'offline payments', 'admin/auction/entry-fee-payments/offline', '2026-11-25 03:19:08'),
(38, 'admin_pages', 3245342357, 'auction', NULL, 'Auction Inhouse Product Create', 'auction inhouse product create', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(39, 'admin_pages', 2805520013, 'auction', NULL, 'Shipping Charge & Return Policy', 'shipping charge & return policy', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(40, 'admin_pages', 3652128278, 'auction', NULL, 'Shipping Fee', 'shipping fee', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(41, 'admin_pages', 187615791, 'auction', NULL, 'Return Policy', 'return policy', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(42, 'admin_pages', 1324183850, 'auction', NULL, 'Auction Information', 'auction information', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(43, 'admin_pages', 3658365170, 'auction', NULL, 'Product Additional Images', 'product additional images', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(44, 'admin_pages', 2185358144, 'auction', NULL, 'Product video', 'product video', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(45, 'admin_pages', 1622247934, 'auction', NULL, 'SEO Section', 'seo section', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(46, 'admin_pages', 1317240025, 'auction', NULL, 'Upload & Analyze Image', 'upload & analyze image', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(47, 'admin_pages', 3149299198, 'auction', NULL, 'Hi There', 'hi there', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(48, 'admin_pages', 1717725316, 'auction', NULL, 'I am here to help you', 'i am here to help you', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(49, 'admin_pages', 627813355, 'auction', NULL, 'Great!', 'great!', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(50, 'admin_pages', 1887399774, 'auction', NULL, 'Suggest Product Name', 'suggest product name', 'admin/auction/products/add', '2026-11-25 03:19:08'),
(51, 'admin_pages', 2107171453, 'auction', NULL, 'Auctions Request List', 'auctions request list', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(52, 'admin_pages', 2779550675, 'auction', NULL, 'Denied Note', 'denied note', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(53, 'admin_pages', 730624652, 'auction', NULL, 'Recreate this auction', 'recreate this auction', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(54, 'admin_pages', 2222554462, 'auction', NULL, 'Pending', 'pending', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(55, 'admin_pages', 346654110, 'auction', NULL, 'Denied', 'denied', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(56, 'admin_pages', 2714265829, 'auction', NULL, 'All Auctions', 'all auctions', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(57, 'admin_pages', 1626020331, 'auction', NULL, 'All', 'all', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(58, 'admin_pages', 1613020065, 'auction', NULL, 'Upcoming', 'upcoming', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(59, 'admin_pages', 2632862302, 'auction', NULL, 'Live', 'live', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(60, 'admin_pages', 2229982256, 'auction', NULL, 'Ready to claim', 'ready to claim', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(61, 'admin_pages', 735555520, 'auction', NULL, 'Purchase complete', 'purchase complete', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(62, 'admin_pages', 2696307670, 'auction', NULL, 'Ready to delivery', 'ready to delivery', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(63, 'admin_pages', 3018579647, 'auction', NULL, 'Ready to deliver', 'ready to deliver', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(64, 'admin_pages', 2614915901, 'auction', NULL, 'On the way', 'on the way', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(65, 'admin_pages', 2086210559, 'auction', NULL, 'Complete', 'complete', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(66, 'admin_pages', 3966838333, 'auction', NULL, 'Delivered', 'delivered', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(67, 'admin_pages', 3704565000, 'auction', NULL, 'Unsold', 'unsold', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(68, 'admin_pages', 3686107357, 'auction', NULL, 'Canceled', 'canceled', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(69, 'admin_pages', 1114178497, 'auction', NULL, 'Approved', 'approved', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(70, 'admin_pages', 3160704985, 'auction', NULL, 'Rejected', 'rejected', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(71, 'admin_pages', 1290285788, 'auction', NULL, 'Auctions', 'auctions', 'admin/auction/products/inhouse/list/all', '2026-11-25 03:19:08'),
(72, 'admin_pages', 2328776264, 'auction', NULL, 'Auction Withdraw Request List', 'auction withdraw request list', 'admin/people/customer/withdraw/list', '2026-11-25 03:19:08'),
(73, 'admin_pages', 27245813, 'auction', NULL, 'Withdraw Request List', 'withdraw request list', 'admin/people/customer/withdraw/list', '2026-11-25 03:19:08'),
(74, 'admin_pages', 4266959575, 'auction', NULL, 'Auction Withdraw Request List', 'auction withdraw request list', 'admin/people/vendors/withdraw-list/auction', '2026-11-25 03:19:08'),
(75, 'admin_pages', 269136031, 'auction', NULL, 'Withdraw Request List', 'withdraw request list', 'admin/people/vendors/withdraw-list/auction', '2026-11-25 03:19:08'),
(76, 'admin_pages', 2037060486, 'auction', NULL, 'Auction Commitments', 'auction commitments', 'admin/settings/auction/company-reliability', '2026-11-25 03:19:08'),
(77, 'admin_pages', 1943684923, 'auction', NULL, 'Pages', 'pages', 'admin/settings/auction/company-reliability', '2026-11-25 03:19:08'),
(78, 'admin_pages', 4184472302, 'auction', NULL, 'Section Preview', 'section preview', 'admin/settings/auction/company-reliability', '2026-11-25 03:19:08'),
(79, 'admin_pages', 1287743253, 'auction', NULL, 'Hero Section Setup', 'hero section setup', 'admin/settings/auction/hero-section', '2026-11-25 03:19:08'),
(80, 'admin_pages', 3826039747, 'auction', NULL, 'Pages', 'pages', 'admin/settings/auction/hero-section', '2026-11-25 03:19:08'),
(81, 'admin_pages', 1582606394, 'auction', NULL, 'Auction Home Page Setup', 'auction home page setup', 'admin/settings/auction/hero-section', '2026-11-25 03:19:08'),
(82, 'admin_pages', 2342762114, 'auction', NULL, 'Auction Configuration', 'auction configuration', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(83, 'admin_pages', 2618438438, 'auction', NULL, 'Auction Feature Availability', 'auction feature availability', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(84, 'admin_pages', 2959836569, 'auction', NULL, 'Auction Setup', 'auction setup', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(85, 'admin_pages', 3073026821, 'auction', NULL, 'Auction default commission', 'auction default commission', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(86, 'admin_pages', 499651834, 'auction', NULL, 'Set vendor wise auction commission', 'set vendor wise auction commission', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(87, 'admin_pages', 3404170167, 'auction', NULL, 'Expired Auction Auto Hide Duration', 'expired auction auto hide duration', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(88, 'admin_pages', 984848736, 'auction', NULL, 'Hide Expired Auction After', 'hide expired auction after', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(89, 'admin_pages', 268815940, 'auction', NULL, 'Auction Entry Fee', 'auction entry fee', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(90, 'admin_pages', 2939436862, 'auction', NULL, 'Entry Fee Percentage (%)', 'entry fee percentage (%)', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(91, 'admin_pages', 226484756, 'auction', NULL, 'Upcoming Auction Visibility Duration', 'upcoming auction visibility duration', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(92, 'admin_pages', 1943832250, 'auction', NULL, 'Visibility Duration', 'visibility duration', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(93, 'admin_pages', 121880658, 'auction', NULL, 'Claim Time Limit for winner', 'claim time limit for winner', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(94, 'admin_pages', 3283681059, 'auction', NULL, 'Time limit', 'time limit', 'admin/settings/business-settings/auction-config', '2026-11-25 03:19:08'),
(95, 'admin_pages', 631655066, 'auction', NULL, 'Auction Order Setup', 'auction order setup', 'admin/settings/business-settings/auction-order-config', '2026-11-25 03:19:08'),
(96, 'admin_pages', 2559777236, 'auction', NULL, 'Show Billing Address', 'show billing address', 'admin/settings/business-settings/auction-order-config', '2026-11-25 03:19:08'),
(97, 'admin_pages', 2140155400, 'auction', NULL, 'Auction Others Setup', 'auction others setup', 'admin/settings/business-settings/auction-others', '2026-11-25 03:19:08'),
(98, 'admin_pages', 2606712267, 'auction', NULL, 'Active Auction For Vendor', 'active auction for vendor', 'admin/settings/business-settings/auction-others', '2026-11-25 03:19:08'),
(99, 'admin_pages', 1387756739, 'auction', NULL, 'Active auction for customer', 'active auction for customer', 'admin/settings/business-settings/auction-others', '2026-11-25 03:19:08'),
(100, 'admin_pages', 2989825769, 'wholesale', NULL, 'Shipping Method', 'shipping method', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(101, 'admin_pages', 3375196707, 'wholesale', NULL, 'Shipping Responsibility', 'shipping responsibility', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(102, 'admin_pages', 895248938, 'wholesale', NULL, 'Third Party Delivery Service', 'third party delivery service', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(103, 'admin_pages', 504293798, 'wholesale', NULL, 'Vendor Delivery Partner Setup', 'vendor delivery partner setup', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(104, 'admin_pages', 1236520692, 'wholesale', NULL, 'Shipping Methods', 'shipping methods', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(105, 'admin_pages', 3295517996, 'wholesale', NULL, 'Add order wise shipping method', 'add order wise shipping method', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(106, 'admin_pages', 3150582462, 'wholesale', NULL, 'List of order wise shipping method', 'list of order wise shipping method', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(107, 'admin_pages', 2098145166, 'wholesale', NULL, 'Category wise shipping cost', 'category wise shipping cost', 'admin/settings/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(108, 'admin_pages', 1464435170, 'common', NULL, 'Create New Blog', 'create new blog', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(109, 'admin_pages', 2792689555, 'common', NULL, 'SEO Section', 'seo section', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(110, 'admin_pages', 3122892184, 'common', NULL, 'Category Setup', 'category setup', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(111, 'admin_pages', 3321361758, 'common', NULL, 'Category List', 'category list', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(112, 'admin_pages', 1161953859, 'common', NULL, 'Add New Category', 'add new category', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(113, 'admin_pages', 539660764, 'common', NULL, 'Update Category', 'update category', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(114, 'admin_pages', 536064862, 'common', NULL, 'AI Assistant', 'ai assistant', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(115, 'admin_pages', 1029089574, 'common', NULL, 'Hi There', 'hi there', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(116, 'admin_pages', 102071805, 'common', NULL, 'I am here to help you', 'i am here to help you', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(117, 'admin_pages', 544906886, 'common', NULL, 'Great!', 'great!', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(118, 'admin_pages', 1301004726, 'common', NULL, 'Suggest Blog Title', 'suggest blog title', 'admin/settings/content/blog/add', '2026-11-25 03:19:08'),
(119, 'admin_pages', 2698620610, 'common', NULL, 'App Download Setup', 'app download setup', 'admin/settings/content/blog/app-download-setup', '2026-11-25 03:19:08'),
(120, 'admin_pages', 158274391, 'common', NULL, 'Blog', 'blog', 'admin/settings/content/blog/app-download-setup', '2026-11-25 03:19:08'),
(121, 'admin_pages', 2991771492, 'common', NULL, 'Download app button', 'download app button', 'admin/settings/content/blog/app-download-setup', '2026-11-25 03:19:08'),
(122, 'admin_pages', 1725627479, 'common', NULL, 'Download button', 'download button', 'admin/settings/content/blog/app-download-setup', '2026-11-25 03:19:08'),
(123, 'admin_pages', 2636833450, 'common', NULL, 'Banner images', 'banner images', 'admin/settings/content/blog/app-download-setup', '2026-11-25 03:19:08'),
(124, 'admin_pages', 3283746186, 'common', NULL, 'Blog Configuration', 'blog configuration', 'admin/settings/content/blog/configuration', '2026-11-25 03:19:08'),
(125, 'admin_pages', 390289581, 'common', NULL, 'Blog Section', 'blog section', 'admin/settings/content/blog/configuration', '2026-11-25 03:19:08'),
(126, 'admin_pages', 3691846695, 'common', NULL, 'Activate Blog', 'activate blog', 'admin/settings/content/blog/configuration', '2026-11-25 03:19:08'),
(127, 'admin_pages', 4062899449, 'common', NULL, 'Intro Section', 'intro section', 'admin/settings/content/blog/configuration', '2026-11-25 03:19:08'),
(128, 'admin_pages', 2307694134, 'common', NULL, 'Priority Setup', 'priority setup', 'admin/settings/content/blog/priority-setup', '2026-11-25 03:19:08'),
(129, 'admin_pages', 1791061723, 'common', NULL, 'Blog', 'blog', 'admin/settings/content/blog/priority-setup', '2026-11-25 03:19:08'),
(130, 'admin_pages', 2386365683, 'common', NULL, 'Blog', 'blog', 'admin/settings/content/blog/view', '2026-11-25 03:19:08'),
(131, 'admin_pages', 1830882822, 'common', NULL, 'Blog posts', 'blog posts', 'admin/settings/content/blog/view', '2026-11-25 03:19:08'),
(132, 'admin_pages', 1412160203, 'common', NULL, 'Delivery Partner Integration', 'delivery partner integration', 'admin/settings/courier/config', '2026-11-25 03:19:08'),
(133, 'admin_pages', 1545921739, 'common', NULL, 'Delivery Partner List', 'delivery partner list', 'admin/settings/courier/config', '2026-11-25 03:19:08'),
(134, 'admin_pages', 2331110120, 'common', NULL, 'Setup', 'setup', 'admin/settings/courier/config', '2026-11-25 03:19:08'),
(135, 'admin_pages', 4087862086, 'common', NULL, 'Status', 'status', 'admin/settings/courier/config', '2026-11-25 03:19:08'),
(136, 'admin_pages', 1101452184, 'common', NULL, 'API Credentials', 'api credentials', 'admin/settings/courier/config', '2026-11-25 03:19:08'),
(137, 'admin_pages', 1438773245, 'common', NULL, 'AI Configuration', 'ai configuration', 'admin/settings/third-party/ai-setting', '2026-11-25 03:19:08'),
(138, 'admin_pages', 486684444, 'common', NULL, 'AI Setup', 'ai setup', 'admin/settings/third-party/ai-setting', '2026-11-25 03:19:08'),
(139, 'admin_pages', 1160457041, 'common', NULL, 'AI Configuration Guideline', 'ai configuration guideline', 'admin/settings/third-party/ai-setting', '2026-11-25 03:19:08'),
(140, 'admin_pages', 974475627, 'common', NULL, 'Setup AI Usage Limit For Customers', 'setup ai usage limit for customers', 'admin/settings/third-party/ai-setting/customers-usage-limits', '2026-11-25 03:19:08'),
(141, 'admin_pages', 3252638436, 'common', NULL, 'AI Setup', 'ai setup', 'admin/settings/third-party/ai-setting/customers-usage-limits', '2026-11-25 03:19:08'),
(142, 'admin_pages', 1916025397, 'common', NULL, 'Customer Limits On Using AI', 'customer limits on using ai', 'admin/settings/third-party/ai-setting/customers-usage-limits', '2026-11-25 03:19:08'),
(143, 'admin_pages', 2367373806, 'common', NULL, 'Customer Usage Limit Guideline', 'customer usage limit guideline', 'admin/settings/third-party/ai-setting/customers-usage-limits', '2026-11-25 03:19:08'),
(144, 'admin_pages', 234958725, 'common', NULL, 'Limit For Section Wise Data Generation', 'limit for section wise data generation', 'admin/settings/third-party/ai-setting/customers-usage-limits', '2026-11-25 03:19:08'),
(145, 'admin_pages', 431111697, 'common', NULL, 'Limit For Image Based Data Generation', 'limit for image based data generation', 'admin/settings/third-party/ai-setting/customers-usage-limits', '2026-11-25 03:19:08'),
(146, 'admin_pages', 4154218159, 'common', NULL, 'Setup AI Usage Limit For Vendors', 'setup ai usage limit for vendors', 'admin/settings/third-party/ai-setting/vendors-usage-limits', '2026-11-25 03:19:08'),
(147, 'admin_pages', 2664016882, 'common', NULL, 'AI Setup', 'ai setup', 'admin/settings/third-party/ai-setting/vendors-usage-limits', '2026-11-25 03:19:08'),
(148, 'admin_pages', 2183440675, 'common', NULL, 'Vendor Limits On Using AI', 'vendor limits on using ai', 'admin/settings/third-party/ai-setting/vendors-usage-limits', '2026-11-25 03:19:08'),
(149, 'admin_pages', 3530250081, 'common', NULL, 'Vendor Usage Limit Guideline', 'vendor usage limit guideline', 'admin/settings/third-party/ai-setting/vendors-usage-limits', '2026-11-25 03:19:08'),
(150, 'admin_pages', 65853652, 'common', NULL, 'Limit For Section Wise Data Generation', 'limit for section wise data generation', 'admin/settings/third-party/ai-setting/vendors-usage-limits', '2026-11-25 03:19:08'),
(151, 'admin_pages', 2570015131, 'common', NULL, 'Limit For Image Based Data Generation', 'limit for image based data generation', 'admin/settings/third-party/ai-setting/vendors-usage-limits', '2026-11-25 03:19:08'),
(152, 'admin_pages', 1572977117, 'common', NULL, 'All VAT/TAX List', 'all vat/tax list', 'admin/settings/vat-tax/auction', '2026-11-25 03:19:08'),
(153, 'admin_pages', 2658166152, 'common', NULL, 'Create Vat/Tax', 'create vat/tax', 'admin/settings/vat-tax/auction', '2026-11-25 03:19:08'),
(154, 'admin_pages', 3835227810, 'common', NULL, 'Edit Vat/Tax', 'edit vat/tax', 'admin/settings/vat-tax/auction', '2026-11-25 03:19:08'),
(155, 'admin_pages', 222304002, 'common', NULL, 'All VAT/TAX List', 'all vat/tax list', 'admin/settings/vat-tax/retail', '2026-11-25 03:19:08'),
(156, 'admin_pages', 3471693496, 'common', NULL, 'Create Vat/Tax', 'create vat/tax', 'admin/settings/vat-tax/retail', '2026-11-25 03:19:08'),
(157, 'admin_pages', 4105446112, 'common', NULL, 'Edit Vat/Tax', 'edit vat/tax', 'admin/settings/vat-tax/retail', '2026-11-25 03:19:08'),
(158, 'admin_pages', 22040739, 'common', NULL, 'Setup Vat/Tax Calculation', 'setup vat/tax calculation', 'admin/settings/vat-tax/system-vat-tax/auction', '2026-11-25 03:19:08'),
(159, 'admin_pages', 2814877390, 'common', NULL, 'Allow Vat/Tax calculation for vendor', 'allow vat/tax calculation for vendor', 'admin/settings/vat-tax/system-vat-tax/auction', '2026-11-25 03:19:08'),
(160, 'admin_pages', 4280845691, 'common', NULL, 'Vat calculation based on product price', 'vat calculation based on product price', 'admin/settings/vat-tax/system-vat-tax/auction', '2026-11-25 03:19:08'),
(161, 'admin_pages', 1796858217, 'common', NULL, 'Additional Setup', 'additional setup', 'admin/settings/vat-tax/system-vat-tax/auction', '2026-11-25 03:19:08'),
(162, 'admin_pages', 801336761, 'common', NULL, 'Setup Vat/Tax Calculation', 'setup vat/tax calculation', 'admin/settings/vat-tax/system-vat-tax/retail', '2026-11-25 03:19:08'),
(163, 'admin_pages', 1603588657, 'common', NULL, 'Allow Vat/Tax calculation for vendor', 'allow vat/tax calculation for vendor', 'admin/settings/vat-tax/system-vat-tax/retail', '2026-11-25 03:19:08'),
(164, 'admin_pages', 325488097, 'common', NULL, 'Vat calculation based on product price', 'vat calculation based on product price', 'admin/settings/vat-tax/system-vat-tax/retail', '2026-11-25 03:19:08'),
(165, 'admin_pages', 2874247202, 'common', NULL, 'Additional Setup', 'additional setup', 'admin/settings/vat-tax/system-vat-tax/retail', '2026-11-25 03:19:08'),
(166, 'admin_pages', 2670373781, 'common', NULL, 'Setup Vat/Tax Calculation', 'setup vat/tax calculation', 'admin/settings/vat-tax/system-vat-tax/wholesale', '2026-11-25 03:19:08'),
(167, 'admin_pages', 1075579249, 'common', NULL, 'Allow Vat/Tax calculation for vendor', 'allow vat/tax calculation for vendor', 'admin/settings/vat-tax/system-vat-tax/wholesale', '2026-11-25 03:19:08'),
(168, 'admin_pages', 4062107184, 'common', NULL, 'Vat calculation based on product price', 'vat calculation based on product price', 'admin/settings/vat-tax/system-vat-tax/wholesale', '2026-11-25 03:19:08'),
(169, 'admin_pages', 1670818050, 'common', NULL, 'Additional Setup', 'additional setup', 'admin/settings/vat-tax/system-vat-tax/wholesale', '2026-11-25 03:19:08'),
(170, 'admin_pages', 4148230560, 'common', NULL, 'All VAT/TAX List', 'all vat/tax list', 'admin/settings/vat-tax/wholesale', '2026-11-25 03:19:08'),
(171, 'admin_pages', 3399916082, 'common', NULL, 'Create Vat/Tax', 'create vat/tax', 'admin/settings/vat-tax/wholesale', '2026-11-25 03:19:08'),
(172, 'admin_pages', 557200879, 'common', NULL, 'Edit Vat/Tax', 'edit vat/tax', 'admin/settings/vat-tax/wholesale', '2026-11-25 03:19:08'),
(173, 'admin_pages', 3348574999, 'wholesale', NULL, 'Wholesale Order Setup', 'wholesale order setup', 'admin/settings/wholesale/order-config', '2026-11-25 03:19:08'),
(174, 'admin_pages', 602385510, 'wholesale', NULL, 'Setup Free Delivery', 'setup free delivery', 'admin/settings/wholesale/order-config', '2026-11-25 03:19:08'),
(175, 'admin_pages', 584306547, 'wholesale', NULL, 'Turn On/Off Free Delivery', 'turn on/off free delivery', 'admin/settings/wholesale/order-config', '2026-11-25 03:19:08'),
(176, 'admin_pages', 3074160882, 'wholesale', NULL, 'Wholesale pages and media', 'wholesale pages and media', 'admin/settings/wholesale/pages-and-media', '2026-11-25 03:19:08'),
(177, 'admin_pages', 197398360, 'wholesale', NULL, 'Wholesale', 'wholesale', 'admin/settings/wholesale/pages-and-media', '2026-11-25 03:19:08'),
(178, 'admin_pages', 3766052167, 'wholesale', NULL, 'Section Preview', 'section preview', 'admin/settings/wholesale/pages-and-media', '2026-11-25 03:19:08'),
(179, 'admin_pages', 3420277075, 'wholesale', NULL, 'Hero Section Setup', 'hero section setup', 'admin/settings/wholesale/pages-and-media', '2026-11-25 03:19:08'),
(180, 'admin_pages', 1541108638, 'wholesale', NULL, 'Wholesale pages and media', 'wholesale pages and media', 'admin/settings/wholesale/pages-and-media/trust-policy', '2026-11-25 03:19:08'),
(181, 'admin_pages', 1674550326, 'wholesale', NULL, 'Wholesale', 'wholesale', 'admin/settings/wholesale/pages-and-media/trust-policy', '2026-11-25 03:19:08'),
(182, 'admin_pages', 29077490, 'wholesale', NULL, 'Trust Policy', 'trust policy', 'admin/settings/wholesale/pages-and-media/trust-policy', '2026-11-25 03:19:08'),
(183, 'admin_pages', 41907537, 'wholesale', NULL, 'Card', 'card', 'admin/settings/wholesale/pages-and-media/trust-policy', '2026-11-25 03:19:08'),
(184, 'admin_pages', 3588508468, 'wholesale', NULL, 'Section Preview', 'section preview', 'admin/settings/wholesale/pages-and-media/trust-policy', '2026-11-25 03:19:08'),
(185, 'admin_pages', 1621383942, 'wholesale', NULL, 'Wholesale Product Setup', 'wholesale product setup', 'admin/settings/wholesale/product-config', '2026-11-25 03:19:08'),
(186, 'admin_pages', 1556534963, 'wholesale', NULL, 'Need Product Approval', 'need product approval', 'admin/settings/wholesale/product-config', '2026-11-25 03:19:08'),
(187, 'admin_pages', 864571124, 'wholesale', NULL, 'Re-order Level', 're-order level', 'admin/settings/wholesale/product-config', '2026-11-25 03:19:08'),
(188, 'admin_pages', 1620190460, 'wholesale', NULL, 'Stock Limit', 'stock limit', 'admin/settings/wholesale/product-config', '2026-11-25 03:19:08'),
(189, 'admin_pages', 105566404, 'wholesale', NULL, 'Personalized Product Recommendation', 'personalized product recommendation', 'admin/settings/wholesale/product-config', '2026-11-25 03:19:08'),
(190, 'admin_pages', 74595948, 'wholesale', NULL, 'Wholesale Refund Setup', 'wholesale refund setup', 'admin/settings/wholesale/refund-config', '2026-11-25 03:19:08'),
(191, 'admin_pages', 367735366, 'wholesale', NULL, 'Wholesale refund order', 'wholesale refund order', 'admin/settings/wholesale/refund-config', '2026-11-25 03:19:08'),
(192, 'admin_pages', 466318214, 'wholesale', NULL, 'Wholesale Vendor Setup', 'wholesale vendor setup', 'admin/settings/wholesale/vendor-config', '2026-11-25 03:19:08'),
(193, 'admin_pages', 2594474716, 'wholesale', NULL, 'Wholesale Configuration', 'wholesale configuration', 'admin/settings/wholesale/wholesale-config', '2026-11-25 03:19:08'),
(194, 'admin_pages', 1244956728, 'wholesale', NULL, 'Wholesale Feature Availability', 'wholesale feature availability', 'admin/settings/wholesale/wholesale-config', '2026-11-25 03:19:08'),
(195, 'admin_pages', 3169417336, 'wholesale', NULL, 'Wholesale Commission', 'wholesale commission', 'admin/settings/wholesale/wholesale-config', '2026-11-25 03:19:08'),
(196, 'admin_pages', 2689552277, 'wholesale', NULL, 'Wholesale default commission', 'wholesale default commission', 'admin/settings/wholesale/wholesale-config', '2026-11-25 03:19:08'),
(197, 'admin_pages', 3531529422, 'wholesale', NULL, 'Set vendor wise wholesale commission', 'set vendor wise wholesale commission', 'admin/settings/wholesale/wholesale-config', '2026-11-25 03:19:08'),
(198, 'admin_pages', 619076543, 'wholesale', NULL, 'Wholesale Announcement', 'wholesale announcement', 'admin/wholesale/announcement', '2026-11-25 03:19:08'),
(199, 'admin_pages', 4000816065, 'wholesale', NULL, 'Wholesale Announcement Setup', 'wholesale announcement setup', 'admin/wholesale/announcement', '2026-11-25 03:19:08'),
(200, 'admin_pages', 3663432624, 'wholesale', NULL, 'Wholesale Attribute', 'wholesale attribute', 'admin/wholesale/attribute/view', '2026-11-25 03:19:08'),
(201, 'admin_pages', 816968722, 'wholesale', NULL, 'Wholesale Attribute Setup', 'wholesale attribute setup', 'admin/wholesale/attribute/view', '2026-11-25 03:19:08'),
(202, 'admin_pages', 843551557, 'wholesale', NULL, 'Wholesale Attribute List', 'wholesale attribute list', 'admin/wholesale/attribute/view', '2026-11-25 03:19:08'),
(203, 'admin_pages', 3391888665, 'wholesale', NULL, 'Add Wholesale Attribute', 'add wholesale attribute', 'admin/wholesale/attribute/view', '2026-11-25 03:19:08'),
(204, 'admin_pages', 115016393, 'wholesale', NULL, 'Update Wholesale Attribute', 'update wholesale attribute', 'admin/wholesale/attribute/view', '2026-11-25 03:19:08'),
(205, 'admin_pages', 3974304814, 'wholesale', NULL, 'Banner', 'banner', 'admin/wholesale/banner/list', '2026-11-25 03:19:08'),
(206, 'admin_pages', 4083557438, 'wholesale', NULL, 'Banner Setup', 'banner setup', 'admin/wholesale/banner/list', '2026-11-25 03:19:08'),
(207, 'admin_pages', 3910737592, 'wholesale', NULL, 'Banner list', 'banner list', 'admin/wholesale/banner/list', '2026-11-25 03:19:08'),
(208, 'admin_pages', 3359459556, 'wholesale', NULL, 'Add banner', 'add banner', 'admin/wholesale/banner/list', '2026-11-25 03:19:08'),
(209, 'admin_pages', 2245682949, 'wholesale', NULL, 'Edit banner', 'edit banner', 'admin/wholesale/banner/list', '2026-11-25 03:19:08'),
(210, 'admin_pages', 2371712865, 'wholesale', NULL, 'Brand Add', 'brand add', 'admin/wholesale/brand/add-new', '2026-11-25 03:19:08'),
(211, 'admin_pages', 2488134555, 'wholesale', NULL, 'Wholesale Brand Setup', 'wholesale brand setup', 'admin/wholesale/brand/add-new', '2026-11-25 03:19:08'),
(212, 'admin_pages', 1763546644, 'wholesale', NULL, 'Wholesale Brand List', 'wholesale brand list', 'admin/wholesale/brand/list', '2026-11-25 03:19:08'),
(213, 'admin_pages', 3618602642, 'wholesale', NULL, 'Wholesale Brand Setup', 'wholesale brand setup', 'admin/wholesale/brand/list', '2026-11-25 03:19:08'),
(214, 'admin_pages', 874942348, 'wholesale', NULL, 'Brand', 'brand', 'admin/wholesale/brand/list', '2026-11-25 03:19:08'),
(215, 'admin_pages', 2268735785, 'wholesale', NULL, 'Meta title and description', 'meta title and description', 'admin/wholesale/brand/list', '2026-11-25 03:19:08'),
(216, 'admin_pages', 538441221, 'wholesale', NULL, 'No meta title set.', 'no meta title set.', 'admin/wholesale/brand/list', '2026-11-25 03:19:08'),
(217, 'admin_pages', 3694748329, 'wholesale', NULL, 'Add Brand', 'add brand', 'admin/wholesale/brand/list', '2026-11-25 03:19:08'),
(218, 'admin_pages', 1014750260, 'wholesale', NULL, 'Campaign', 'campaign', 'admin/wholesale/campaign', '2026-11-25 03:19:08'),
(219, 'admin_pages', 2111475255, 'wholesale', NULL, 'No Campaign Created Yet !', 'no campaign created yet !', 'admin/wholesale/campaign', '2026-11-25 03:19:08'),
(220, 'admin_pages', 2543983745, 'wholesale', NULL, 'Campaign', 'campaign', 'admin/wholesale/campaign/create', '2026-11-25 03:19:08'),
(221, 'admin_pages', 2187350487, 'wholesale', NULL, 'Update Campaign', 'update campaign', 'admin/wholesale/campaign/create', '2026-11-25 03:19:08'),
(222, 'admin_pages', 4081815269, 'wholesale', NULL, 'Campaign', 'campaign', 'admin/wholesale/campaign/list', '2026-11-25 03:19:08'),
(223, 'admin_pages', 2695470171, 'wholesale', NULL, 'Campaign List', 'campaign list', 'admin/wholesale/campaign/list', '2026-11-25 03:19:08'),
(224, 'admin_pages', 3271728342, 'wholesale', NULL, 'Category', 'category', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(225, 'admin_pages', 405639798, 'wholesale', NULL, 'Category Setup', 'category setup', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(226, 'admin_pages', 2895735165, 'wholesale', NULL, 'Category List', 'category list', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(227, 'admin_pages', 4117828015, 'wholesale', NULL, 'Add Sub Category', 'add sub category', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(228, 'admin_pages', 139444492, 'wholesale', NULL, 'Add Sub Sub Category', 'add sub sub category', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(229, 'admin_pages', 3999770724, 'wholesale', NULL, 'Add Category', 'add category', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(230, 'admin_pages', 1814212683, 'wholesale', NULL, 'Sub Category', 'sub category', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(231, 'admin_pages', 2444035395, 'wholesale', NULL, 'Sub Sub Category', 'sub sub category', 'admin/wholesale/category/view', '2026-11-25 03:19:08'),
(232, 'admin_pages', 2224174061, 'wholesale', NULL, 'Coupon Add', 'coupon add', 'admin/wholesale/coupon/add', '2026-11-25 03:19:08'),
(233, 'admin_pages', 2170513771, 'wholesale', NULL, 'Coupon setup', 'coupon setup', 'admin/wholesale/coupon/add', '2026-11-25 03:19:08'),
(234, 'admin_pages', 3610496638, 'wholesale', NULL, 'Coupon list', 'coupon list', 'admin/wholesale/coupon/add', '2026-11-25 03:19:08'),
(235, 'admin_pages', 2237778922, 'wholesale', NULL, 'Wholesale Dashboard', 'wholesale dashboard', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(236, 'admin_pages', 1390343358, 'wholesale', NULL, 'Welcome', 'welcome', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(237, 'admin_pages', 1722718633, 'wholesale', NULL, 'Business Analytics', 'business analytics', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(238, 'admin_pages', 2766531516, 'wholesale', NULL, 'Wholesale Performance', 'wholesale performance', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(239, 'admin_pages', 2767662183, 'wholesale', NULL, 'User Overview', 'user overview', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(240, 'admin_pages', 1392350926, 'wholesale', NULL, 'Users', 'users', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(241, 'admin_pages', 3341000704, 'wholesale', NULL, 'Order Statistics', 'order statistics', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(242, 'admin_pages', 4164540819, 'wholesale', NULL, 'Earning Statistics', 'earning statistics', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(243, 'admin_pages', 2524560797, 'wholesale', NULL, 'Top customers', 'top customers', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(244, 'admin_pages', 418729674, 'wholesale', NULL, 'Manufacturers', 'manufacturers', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(245, 'admin_pages', 2714475924, 'wholesale', NULL, 'Top Manufacturers', 'top manufacturers', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(246, 'admin_pages', 464023123, 'wholesale', NULL, 'Top Performing Manufacturers', 'top performing manufacturers', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(247, 'admin_pages', 2103244082, 'wholesale', NULL, 'Wholesale Products', 'wholesale products', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(248, 'admin_pages', 1979716752, 'wholesale', NULL, 'Inhouse Top Products', 'inhouse top products', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(249, 'admin_pages', 3935278788, 'wholesale', NULL, 'Vendor Top Products', 'vendor top products', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(250, 'admin_pages', 3289866028, 'wholesale', NULL, 'Wholesale Insights', 'wholesale insights', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(251, 'admin_pages', 1864688711, 'wholesale', NULL, 'Not available', 'not available', 'admin/wholesale/dashboard', '2026-11-25 03:19:08'),
(252, 'admin_pages', 3441680592, 'wholesale', NULL, 'Wholesale Send Notification', 'wholesale send notification', 'admin/wholesale/notification/index', '2026-11-25 03:19:08'),
(253, 'admin_pages', 4032763658, 'wholesale', NULL, 'Wholesale Notification List', 'wholesale notification list', 'admin/wholesale/notification/index', '2026-11-25 03:19:08'),
(254, 'admin_pages', 1054220743, 'wholesale', NULL, 'Send notification', 'send notification', 'admin/wholesale/notification/index', '2026-11-25 03:19:08'),
(255, 'admin_pages', 1102539523, 'wholesale', NULL, 'Update Wholesale Notification', 'update wholesale notification', 'admin/wholesale/notification/index', '2026-11-25 03:19:08'),
(256, 'admin_pages', 1602094723, 'wholesale', NULL, 'All Orders', 'all orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(257, 'admin_pages', 1509193291, 'wholesale', NULL, 'Order List', 'order list', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(258, 'admin_pages', 1284076433, 'wholesale', NULL, 'Current order summary', 'current order summary', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(259, 'admin_pages', 491728329, 'wholesale', NULL, 'Pending Orders', 'pending orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(260, 'admin_pages', 431115924, 'wholesale', NULL, 'Confirmed orders', 'confirmed orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(261, 'admin_pages', 392489883, 'wholesale', NULL, 'Packaging Orders', 'packaging orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(262, 'admin_pages', 328530358, 'wholesale', NULL, 'Out for delivery orders', 'out for delivery orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(263, 'admin_pages', 1790878671, 'wholesale', NULL, 'Delivered orders', 'delivered orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(264, 'admin_pages', 475732212, 'wholesale', NULL, 'Returned orders', 'returned orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(265, 'admin_pages', 3061648565, 'wholesale', NULL, 'Failed to deliver orders', 'failed to deliver orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(266, 'admin_pages', 371940061, 'wholesale', NULL, 'Canceled Orders', 'canceled orders', 'admin/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(267, 'admin_pages', 1003006086, 'wholesale', NULL, 'Wholesale product update', 'wholesale product update', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(268, 'admin_pages', 2535903134, 'wholesale', NULL, 'Update Product', 'update product', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(269, 'admin_pages', 759851269, 'wholesale', NULL, 'Add New Product', 'add new product', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(270, 'admin_pages', 662828789, 'wholesale', NULL, 'Stock & Price', 'stock & price', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(271, 'admin_pages', 198390367, 'wholesale', NULL, 'Image & Media', 'image & media', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(272, 'admin_pages', 3149348834, 'wholesale', NULL, 'FAQ & SEO', 'faq & seo', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(273, 'admin_pages', 2985813798, 'wholesale', NULL, 'Product Variation', 'product variation', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(274, 'admin_pages', 1898172276, 'wholesale', NULL, 'Stock Setup', 'stock setup', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(275, 'admin_pages', 2190149605, 'wholesale', NULL, 'Pricing Setup', 'pricing setup', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(276, 'admin_pages', 3086434064, 'wholesale', NULL, 'Upload image', 'upload image', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(277, 'admin_pages', 1752912751, 'wholesale', NULL, 'Product additional images', 'product additional images', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(278, 'admin_pages', 1459583012, 'wholesale', NULL, 'Product video', 'product video', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(279, 'admin_pages', 2391997001, 'wholesale', NULL, 'Update FAQ', 'update faq', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(280, 'admin_pages', 824018908, 'wholesale', NULL, 'Add FAQ', 'add faq', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(281, 'admin_pages', 1379974936, 'wholesale', NULL, 'FAQ List', 'faq list', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(282, 'admin_pages', 3277912377, 'wholesale', NULL, 'SEO Section', 'seo section', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(283, 'admin_pages', 697691230, 'wholesale', NULL, 'AI Assistant', 'ai assistant', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(284, 'admin_pages', 400979367, 'wholesale', NULL, 'Upload & Analyze Image', 'upload & analyze image', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(285, 'admin_pages', 1980163129, 'wholesale', NULL, 'Generate Product Name', 'generate product name', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(286, 'admin_pages', 2344038036, 'wholesale', NULL, 'Hi There', 'hi there', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(287, 'admin_pages', 2958426616, 'wholesale', NULL, 'I am here to help you', 'i am here to help you', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(288, 'admin_pages', 2186703639, 'wholesale', NULL, 'Great!', 'great!', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(289, 'admin_pages', 2461400062, 'wholesale', NULL, 'Suggest Product Name', 'suggest product name', 'admin/wholesale/products/add', '2026-11-25 03:19:08'),
(290, 'admin_pages', 2126215949, 'wholesale', NULL, 'Wholesale Product List', 'wholesale product list', 'admin/wholesale/products/list', '2026-11-25 03:19:08'),
(291, 'admin_pages', 568425060, 'wholesale', NULL, 'In house product list', 'in house product list', 'admin/wholesale/products/list', '2026-11-25 03:19:08'),
(292, 'admin_pages', 2474552445, 'wholesale', NULL, 'Product', 'product', 'admin/wholesale/products/list', '2026-11-25 03:19:08'),
(293, 'admin_pages', 2000133961, 'wholesale', NULL, 'Wholesale Product Gallery', 'wholesale product gallery', 'admin/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(294, 'admin_pages', 73009200, 'wholesale', NULL, 'Product Gallery', 'product gallery', 'admin/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(295, 'admin_pages', 3767585477, 'wholesale', NULL, 'General Information', 'general information', 'admin/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(296, 'admin_pages', 2365376601, 'wholesale', NULL, 'Product Gallery Info', 'product gallery info', 'admin/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(297, 'admin_pages', 2514560374, 'wholesale', NULL, 'Wholesale limited stock', 'wholesale limited stock', 'admin/wholesale/products/stock-limit-list', '2026-11-25 03:19:08'),
(298, 'admin_pages', 516159874, 'wholesale', NULL, 'Limited stocked products', 'limited stocked products', 'admin/wholesale/products/stock-limit-list', '2026-11-25 03:19:08'),
(299, 'admin_pages', 3820973582, 'wholesale', NULL, 'Product', 'product', 'admin/wholesale/products/stock-limit-list', '2026-11-25 03:19:08'),
(300, 'admin_pages', 1473878396, 'wholesale', NULL, 'New product requests', 'new product requests', 'admin/wholesale/products/vendor/new', '2026-11-25 03:19:08'),
(301, 'admin_pages', 3878596668, 'wholesale', NULL, 'Product update requests', 'product update requests', 'admin/wholesale/products/vendor/new', '2026-11-25 03:19:08'),
(302, 'admin_pages', 2656954860, 'wholesale', NULL, 'Approved products', 'approved products', 'admin/wholesale/products/vendor/new', '2026-11-25 03:19:08'),
(303, 'admin_pages', 3268346251, 'wholesale', NULL, 'Denied products', 'denied products', 'admin/wholesale/products/vendor/new', '2026-11-25 03:19:08'),
(304, 'admin_pages', 2551807923, 'wholesale', NULL, 'Wholesale refund requests', 'wholesale refund requests', 'admin/wholesale/refund-section/refund/list/pending', '2026-11-25 03:19:08'),
(305, 'admin_pages', 1201708331, 'wholesale', NULL, 'Refund request list', 'refund request list', 'admin/wholesale/refund-section/refund/list/pending', '2026-11-25 03:19:08'),
(306, 'admin_pages', 3943736229, 'wholesale', NULL, 'Subcategory', 'subcategory', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(307, 'admin_pages', 2461804709, 'wholesale', NULL, 'Sub Category Setup', 'sub category setup', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(308, 'admin_pages', 1491752550, 'wholesale', NULL, 'Sub Category List', 'sub category list', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(309, 'admin_pages', 2943676081, 'wholesale', NULL, 'Add Sub Category', 'add sub category', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(310, 'admin_pages', 4040727010, 'wholesale', NULL, 'Add Sub Sub Category', 'add sub sub category', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(311, 'admin_pages', 636759925, 'wholesale', NULL, 'Add Category', 'add category', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(312, 'admin_pages', 39629444, 'wholesale', NULL, 'Category', 'category', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(313, 'admin_pages', 2813409114, 'wholesale', NULL, 'Sub Category', 'sub category', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(314, 'admin_pages', 3416848989, 'wholesale', NULL, 'Sub Sub Category', 'sub sub category', 'admin/wholesale/sub-category/view', '2026-11-25 03:19:08'),
(315, 'admin_pages', 4042053203, 'wholesale', NULL, 'Sub Sub Category', 'sub sub category', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(316, 'admin_pages', 1301093291, 'wholesale', NULL, 'Sub Sub Category Setup', 'sub sub category setup', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(317, 'admin_pages', 154573770, 'wholesale', NULL, 'Sub Sub Category List', 'sub sub category list', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(318, 'admin_pages', 1474541151, 'wholesale', NULL, 'Add Sub Category', 'add sub category', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(319, 'admin_pages', 699512338, 'wholesale', NULL, 'Add Sub Sub Category', 'add sub sub category', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(320, 'admin_pages', 2146553963, 'wholesale', NULL, 'Add Category', 'add category', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(321, 'admin_pages', 3385800085, 'wholesale', NULL, 'Category', 'category', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08'),
(322, 'admin_pages', 4256483396, 'wholesale', NULL, 'Sub Category', 'sub category', 'admin/wholesale/sub-sub-category/view', '2026-11-25 03:19:08');
INSERT INTO `advanced_search_records` (`id`, `record_type`, `record_id`, `business_module`, `seller_id`, `title`, `search_text`, `reference`, `updated_at`) VALUES
(323, 'vendor_pages', 12839844, 'auction', NULL, 'Auction Dashboard', 'auction dashboard', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(324, 'vendor_pages', 2359726842, 'auction', NULL, 'Welcome', 'welcome', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(325, 'vendor_pages', 2217378320, 'auction', NULL, 'Business Analytics', 'business analytics', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(326, 'vendor_pages', 3172917238, 'auction', NULL, 'Live Auctions', 'live auctions', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(327, 'vendor_pages', 2970417287, 'auction', NULL, 'Auction Lifecycle', 'auction lifecycle', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(328, 'vendor_pages', 299656309, 'auction', NULL, 'Sales & Revenue', 'sales & revenue', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(329, 'vendor_pages', 3201023955, 'auction', NULL, 'Auctions Performance', 'auctions performance', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(330, 'vendor_pages', 2172698798, 'auction', NULL, 'Bid Activity', 'bid activity', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(331, 'vendor_pages', 1837066870, 'auction', NULL, 'Auction Outcomes', 'auction outcomes', 'vendor/auction/dashboard', '2026-11-25 03:19:08'),
(332, 'vendor_pages', 3968921263, 'auction', NULL, 'Auction Product create', 'auction product create', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(333, 'vendor_pages', 1455924624, 'auction', NULL, 'Basic Setup', 'basic setup', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(334, 'vendor_pages', 3016815028, 'auction', NULL, 'Click to upload', 'click to upload', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(335, 'vendor_pages', 921516240, 'auction', NULL, 'Or drag and drop', 'or drag and drop', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(336, 'vendor_pages', 2158052366, 'auction', NULL, 'General Setup', 'general setup', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(337, 'vendor_pages', 3423296031, 'auction', NULL, 'Shipping Charge & Return Policy', 'shipping charge & return policy', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(338, 'vendor_pages', 1208578857, 'auction', NULL, 'Shipping Fee', 'shipping fee', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(339, 'vendor_pages', 3185131887, 'auction', NULL, 'Return Policy', 'return policy', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(340, 'vendor_pages', 1575048825, 'auction', NULL, 'Auction Information', 'auction information', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(341, 'vendor_pages', 2000884526, 'auction', NULL, 'Product Additional Images', 'product additional images', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(342, 'vendor_pages', 884367360, 'auction', NULL, 'Product video', 'product video', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(343, 'vendor_pages', 2728403376, 'auction', NULL, 'SEO Section', 'seo section', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(344, 'vendor_pages', 4077523565, 'auction', NULL, 'Upload & Analyze Image', 'upload & analyze image', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(345, 'vendor_pages', 1427528257, 'auction', NULL, 'Hi There', 'hi there', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(346, 'vendor_pages', 1392427124, 'auction', NULL, 'I am here to help you', 'i am here to help you', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(347, 'vendor_pages', 2995970819, 'auction', NULL, 'Great!', 'great!', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(348, 'vendor_pages', 2181980983, 'auction', NULL, 'Suggest Product Name', 'suggest product name', 'vendor/auction/products/add', '2026-11-25 03:19:08'),
(349, 'vendor_pages', 2125178815, 'auction', NULL, 'Auctions Request List', 'auctions request list', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(350, 'vendor_pages', 73753871, 'auction', NULL, 'Denied Note', 'denied note', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(351, 'vendor_pages', 259531677, 'auction', NULL, 'Recreate this auction', 'recreate this auction', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(352, 'vendor_pages', 772554732, 'auction', NULL, 'All Auctions', 'all auctions', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(353, 'vendor_pages', 2289537415, 'auction', NULL, 'Upcoming', 'upcoming', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(354, 'vendor_pages', 2935050720, 'auction', NULL, 'Live', 'live', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(355, 'vendor_pages', 2686919914, 'auction', NULL, 'Ready To Claim', 'ready to claim', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(356, 'vendor_pages', 1520451762, 'auction', NULL, 'Purchase Complete', 'purchase complete', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(357, 'vendor_pages', 1971398139, 'auction', NULL, 'Ready To Deliver', 'ready to deliver', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(358, 'vendor_pages', 2209993116, 'auction', NULL, 'On The Way', 'on the way', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(359, 'vendor_pages', 2483691993, 'auction', NULL, 'Complete', 'complete', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(360, 'vendor_pages', 1049948394, 'auction', NULL, 'Delivered', 'delivered', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(361, 'vendor_pages', 753685965, 'auction', NULL, 'Unsold', 'unsold', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(362, 'vendor_pages', 870753019, 'auction', NULL, 'Canceled', 'canceled', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(363, 'vendor_pages', 2763725050, 'auction', NULL, 'Auctions', 'auctions', 'vendor/auction/products/list/request', '2026-11-25 03:19:08'),
(364, 'vendor_pages', 3332799124, 'auction', NULL, 'Auction Sales Report', 'auction sales report', 'vendor/auction/reports/sales', '2026-11-25 03:19:08'),
(365, 'vendor_pages', 2476141490, 'auction', NULL, 'Filter Data', 'filter data', 'vendor/auction/reports/sales', '2026-11-25 03:19:08'),
(366, 'vendor_pages', 1947067253, 'auction', NULL, 'Sales Overview', 'sales overview', 'vendor/auction/reports/sales', '2026-11-25 03:19:08'),
(367, 'vendor_pages', 1161185310, 'auction', NULL, 'Auction Sales Trend', 'auction sales trend', 'vendor/auction/reports/sales', '2026-11-25 03:19:08'),
(368, 'vendor_pages', 3487153186, 'auction', NULL, 'Sales Breakdown', 'sales breakdown', 'vendor/auction/reports/sales', '2026-11-25 03:19:08'),
(369, 'vendor_pages', 3591249684, 'auction', NULL, 'Auction List', 'auction list', 'vendor/auction/reports/sales', '2026-11-25 03:19:08'),
(370, 'vendor_pages', 1996643621, 'auction', NULL, 'Transaction History', 'transaction history', 'vendor/auction/reports/transaction-history', '2026-11-25 03:19:08'),
(371, 'vendor_pages', 1117443555, 'auction', NULL, 'Transaction with Admin', 'transaction with admin', 'vendor/auction/reports/transaction-history', '2026-11-25 03:19:08'),
(372, 'vendor_pages', 902517042, 'auction', NULL, 'Transaction List', 'transaction list', 'vendor/auction/reports/transaction-history', '2026-11-25 03:19:08'),
(373, 'vendor_pages', 1622873251, 'auction', NULL, 'Auction VAT Report', 'auction vat report', 'vendor/auction/reports/vat-report', '2026-11-25 03:19:08'),
(374, 'vendor_pages', 356831708, 'auction', NULL, 'All VAT', 'all vat', 'vendor/auction/reports/vat-report', '2026-11-25 03:19:08'),
(375, 'vendor_pages', 767632411, 'auction', NULL, 'No Data Found', 'no data found', 'vendor/auction/reports/vat-report', '2026-11-25 03:19:08'),
(376, 'vendor_pages', 804995851, 'auction', NULL, 'Details', 'details', 'vendor/auction/reports/vat-report', '2026-11-25 03:19:08'),
(377, 'vendor_pages', 673236285, 'auction', NULL, 'Auction ID', 'auction id', 'vendor/auction/reports/vat-report', '2026-11-25 03:19:08'),
(378, 'vendor_pages', 415995552, 'wholesale', NULL, 'Add Shipping', 'add shipping', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(379, 'vendor_pages', 740559944, 'wholesale', NULL, 'Shipping Method', 'shipping method', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(380, 'vendor_pages', 3678203924, 'wholesale', NULL, 'Delivery Zone', 'delivery zone', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(381, 'vendor_pages', 1663378085, 'wholesale', NULL, 'Shipping Methods', 'shipping methods', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(382, 'vendor_pages', 2912616922, 'wholesale', NULL, 'Add order wise shipping method', 'add order wise shipping method', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(383, 'vendor_pages', 1418761309, 'wholesale', NULL, 'Order wise shipping method', 'order wise shipping method', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(384, 'vendor_pages', 953716159, 'wholesale', NULL, 'Category wise shipping cost', 'category wise shipping cost', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(385, 'vendor_pages', 1812772054, 'wholesale', NULL, 'Wholesale', 'wholesale', 'vendor/business-settings/shipping-method/wholesale', '2026-11-25 03:19:08'),
(386, 'vendor_pages', 4082238605, 'common', NULL, 'Delivery Partner Integration', 'delivery partner integration', 'vendor/courier/config', '2026-11-25 03:19:08'),
(387, 'vendor_pages', 2067251265, 'common', NULL, 'Delivery Partner List', 'delivery partner list', 'vendor/courier/config', '2026-11-25 03:19:08'),
(388, 'vendor_pages', 2939512402, 'common', NULL, 'Setup', 'setup', 'vendor/courier/config', '2026-11-25 03:19:08'),
(389, 'vendor_pages', 3627437400, 'common', NULL, 'Status', 'status', 'vendor/courier/config', '2026-11-25 03:19:08'),
(390, 'vendor_pages', 997876933, 'common', NULL, 'API Credentials', 'api credentials', 'vendor/courier/config', '2026-11-25 03:19:08'),
(391, 'vendor_pages', 2704628014, 'wholesale', NULL, 'Campaign', 'campaign', 'vendor/wholesale/campaign', '2026-11-25 03:19:08'),
(392, 'vendor_pages', 341941652, 'wholesale', NULL, 'Campaign List', 'campaign list', 'vendor/wholesale/campaign', '2026-11-25 03:19:08'),
(393, 'vendor_pages', 878597233, 'wholesale', NULL, 'Coupon Add', 'coupon add', 'vendor/wholesale/coupon/index', '2026-11-25 03:19:08'),
(394, 'vendor_pages', 1980228436, 'wholesale', NULL, 'Coupon setup', 'coupon setup', 'vendor/wholesale/coupon/index', '2026-11-25 03:19:08'),
(395, 'vendor_pages', 3991842026, 'wholesale', NULL, 'Coupon list', 'coupon list', 'vendor/wholesale/coupon/index', '2026-11-25 03:19:08'),
(396, 'vendor_pages', 2023652373, 'wholesale', NULL, 'Wholesale Dashboard', 'wholesale dashboard', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(397, 'vendor_pages', 3307715670, 'wholesale', NULL, 'Welcome', 'welcome', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(398, 'vendor_pages', 1764054070, 'wholesale', NULL, 'Business Analytics', 'business analytics', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(399, 'vendor_pages', 1452599253, 'wholesale', NULL, 'Wholesale Performance', 'wholesale performance', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(400, 'vendor_pages', 4177904060, 'wholesale', NULL, 'Product Performance', 'product performance', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(401, 'vendor_pages', 1926707373, 'wholesale', NULL, 'Wholesale Products', 'wholesale products', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(402, 'vendor_pages', 3416036019, 'wholesale', NULL, 'Wholesale Insights', 'wholesale insights', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(403, 'vendor_pages', 1294992218, 'wholesale', NULL, 'Order Statistics', 'order statistics', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(404, 'vendor_pages', 4155642892, 'wholesale', NULL, 'Earning Statistics', 'earning statistics', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(405, 'vendor_pages', 1819076140, 'wholesale', NULL, 'Top Selling Products', 'top selling products', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(406, 'vendor_pages', 4031413084, 'wholesale', NULL, 'Most Rated Products', 'most rated products', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(407, 'vendor_pages', 4269971832, 'wholesale', NULL, 'Not available', 'not available', 'vendor/wholesale/dashboard', '2026-11-25 03:19:08'),
(408, 'vendor_pages', 2051317561, 'wholesale', NULL, 'All Orders', 'all orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(409, 'vendor_pages', 3555185937, 'wholesale', NULL, 'Order List', 'order list', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(410, 'vendor_pages', 3275857989, 'wholesale', NULL, 'Current order summary', 'current order summary', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(411, 'vendor_pages', 239274650, 'wholesale', NULL, 'Pending Orders', 'pending orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(412, 'vendor_pages', 758048356, 'wholesale', NULL, 'Confirmed orders', 'confirmed orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(413, 'vendor_pages', 603472747, 'wholesale', NULL, 'Packaging Orders', 'packaging orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(414, 'vendor_pages', 3910857995, 'wholesale', NULL, 'Out for delivery orders', 'out for delivery orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(415, 'vendor_pages', 1579289407, 'wholesale', NULL, 'Delivered orders', 'delivered orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(416, 'vendor_pages', 3995735197, 'wholesale', NULL, 'Returned orders', 'returned orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(417, 'vendor_pages', 56053128, 'wholesale', NULL, 'Failed to deliver orders', 'failed to deliver orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(418, 'vendor_pages', 3831125684, 'wholesale', NULL, 'Canceled Orders', 'canceled orders', 'vendor/wholesale/orders/list/all', '2026-11-25 03:19:08'),
(419, 'vendor_pages', 64375652, 'wholesale', NULL, 'Wholesale product update', 'wholesale product update', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(420, 'vendor_pages', 470967511, 'wholesale', NULL, 'Update Product', 'update product', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(421, 'vendor_pages', 583115930, 'wholesale', NULL, 'Add New Product', 'add new product', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(422, 'vendor_pages', 1761345392, 'wholesale', NULL, 'General Setup', 'general setup', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(423, 'vendor_pages', 2912048559, 'wholesale', NULL, 'Stock & Price', 'stock & price', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(424, 'vendor_pages', 2176880901, 'wholesale', NULL, 'Image & Media', 'image & media', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(425, 'vendor_pages', 2040960940, 'wholesale', NULL, 'FAQ & SEO', 'faq & seo', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(426, 'vendor_pages', 2180052569, 'wholesale', NULL, 'Basic Setup', 'basic setup', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(427, 'vendor_pages', 2734407797, 'wholesale', NULL, 'Product Variation', 'product variation', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(428, 'vendor_pages', 3352577076, 'wholesale', NULL, 'Stock Setup', 'stock setup', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(429, 'vendor_pages', 144221375, 'wholesale', NULL, 'Pricing Setup', 'pricing setup', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(430, 'vendor_pages', 3248326923, 'wholesale', NULL, 'Upload image', 'upload image', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(431, 'vendor_pages', 1591682962, 'wholesale', NULL, 'Click to upload', 'click to upload', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(432, 'vendor_pages', 3826103035, 'wholesale', NULL, 'Or drag and drop', 'or drag and drop', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(433, 'vendor_pages', 3913977201, 'wholesale', NULL, 'Product additional images', 'product additional images', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(434, 'vendor_pages', 3706510206, 'wholesale', NULL, 'Product video', 'product video', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(435, 'vendor_pages', 523536246, 'wholesale', NULL, 'Update FAQ', 'update faq', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(436, 'vendor_pages', 1781369318, 'wholesale', NULL, 'Add FAQ', 'add faq', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(437, 'vendor_pages', 2484557476, 'wholesale', NULL, 'FAQ List', 'faq list', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(438, 'vendor_pages', 1972859513, 'wholesale', NULL, 'SEO Section', 'seo section', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(439, 'vendor_pages', 1610570309, 'wholesale', NULL, 'AI Assistant', 'ai assistant', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(440, 'vendor_pages', 1027993549, 'wholesale', NULL, 'Upload & Analyze Image', 'upload & analyze image', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(441, 'vendor_pages', 3132562114, 'wholesale', NULL, 'Generate Product Name', 'generate product name', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(442, 'vendor_pages', 1306576680, 'wholesale', NULL, 'Hi There', 'hi there', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(443, 'vendor_pages', 2095578883, 'wholesale', NULL, 'I am here to help you', 'i am here to help you', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(444, 'vendor_pages', 1828082856, 'wholesale', NULL, 'Great!', 'great!', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(445, 'vendor_pages', 792499530, 'wholesale', NULL, 'Suggest Product Name', 'suggest product name', 'vendor/wholesale/products/add', '2026-11-25 03:19:08'),
(446, 'vendor_pages', 293171337, 'wholesale', NULL, 'Wholesale Bulk Import', 'wholesale bulk import', 'vendor/wholesale/products/bulk-import', '2026-11-25 03:19:08'),
(447, 'vendor_pages', 604048546, 'wholesale', NULL, 'Bulk Import', 'bulk import', 'vendor/wholesale/products/bulk-import', '2026-11-25 03:19:08'),
(448, 'vendor_pages', 2432169079, 'wholesale', NULL, 'Product list', 'product list', 'vendor/wholesale/products/list/all', '2026-11-25 03:19:08'),
(449, 'vendor_pages', 1070467223, 'wholesale', NULL, 'Product', 'product', 'vendor/wholesale/products/list/all', '2026-11-25 03:19:08'),
(450, 'vendor_pages', 3415477594, 'wholesale', NULL, 'New product requests', 'new product requests', 'vendor/wholesale/products/list/all', '2026-11-25 03:19:08'),
(451, 'vendor_pages', 705783700, 'wholesale', NULL, 'Approved products', 'approved products', 'vendor/wholesale/products/list/all', '2026-11-25 03:19:08'),
(452, 'vendor_pages', 1078952549, 'wholesale', NULL, 'Denied products', 'denied products', 'vendor/wholesale/products/list/all', '2026-11-25 03:19:08'),
(453, 'vendor_pages', 3250590729, 'wholesale', NULL, 'Product Gallery', 'product gallery', 'vendor/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(454, 'vendor_pages', 1206486629, 'wholesale', NULL, 'General Information', 'general information', 'vendor/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(455, 'vendor_pages', 1519194877, 'wholesale', NULL, 'Product Gallery Info', 'product gallery info', 'vendor/wholesale/products/product-gallery', '2026-11-25 03:19:08'),
(456, 'vendor_pages', 3817575277, 'wholesale', NULL, 'Wholesale limited stock', 'wholesale limited stock', 'vendor/wholesale/products/stock-limit-list', '2026-11-25 03:19:08'),
(457, 'vendor_pages', 1356659159, 'wholesale', NULL, 'Limited stocked products', 'limited stocked products', 'vendor/wholesale/products/stock-limit-list', '2026-11-25 03:19:08'),
(458, 'vendor_pages', 3799433525, 'wholesale', NULL, 'Wholesale Refund Requests', 'wholesale refund requests', 'vendor/wholesale/refund/list/pending', '2026-11-25 03:19:08'),
(459, 'vendor_pages', 217233951, 'wholesale', NULL, 'Refund Requests', 'refund requests', 'vendor/wholesale/refund/list/pending', '2026-11-25 03:19:08'),
(460, 'vendor_pages', 2189992467, 'wholesale', NULL, 'Wholesale Product Reviews', 'wholesale product reviews', 'vendor/wholesale/reviews/index', '2026-11-25 03:19:08'),
(461, 'vendor_pages', 1606602672, 'wholesale', NULL, 'Product Reviews', 'product reviews', 'vendor/wholesale/reviews/index', '2026-11-25 03:19:08'),
(462, 'vendor_pages', 3120690705, 'wholesale', NULL, 'Review', 'review', 'vendor/wholesale/reviews/index', '2026-11-25 03:19:08'),
(463, 'vendor_pages', 2472101812, 'wholesale', NULL, 'Reply from admin', 'reply from admin', 'vendor/wholesale/reviews/index', '2026-11-25 03:19:08'),
(464, 'vendor_pages', 2389387050, 'wholesale', NULL, 'Reply from seller', 'reply from seller', 'vendor/wholesale/reviews/index', '2026-11-25 03:19:08'),
(465, 'vendor_pages', 4067425544, 'wholesale', NULL, 'Review Reply', 'review reply', 'vendor/wholesale/reviews/index', '2026-11-25 03:19:08');

-- --------------------------------------------------------

--
-- Table structure for table `ai_chat_messages`
--

CREATE TABLE `ai_chat_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `session_id` bigint(20) UNSIGNED NOT NULL,
  `role` enum('user','assistant','tool') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'user',
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `meta` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ai_chat_sessions`
--

CREATE TABLE `ai_chat_sessions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) UNSIGNED DEFAULT NULL,
  `guest_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `title` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `locale` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en',
  `context` json DEFAULT NULL,
  `last_activity_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ai_settings`
--

CREATE TABLE `ai_settings` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `ai_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `base_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `api_key` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `organization_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `generate_limit` int(11) NOT NULL DEFAULT '0',
  `image_upload_limit` int(11) NOT NULL DEFAULT '0',
  `customer_generate_limit` int(11) NOT NULL DEFAULT '0',
  `customer_image_upload_limit` int(11) NOT NULL DEFAULT '0',
  `settings` json DEFAULT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ai_setting_logs`
--

CREATE TABLE `ai_setting_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL,
  `total_generated_count` int(11) NOT NULL DEFAULT '0',
  `total_image_generated_count` int(11) NOT NULL DEFAULT '0',
  `limit_at_time` int(11) DEFAULT NULL,
  `section_usage` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `analytic_scripts`
--

CREATE TABLE `analytic_scripts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `script_id` text COLLATE utf8mb4_unicode_ci,
  `script` longtext COLLATE utf8mb4_unicode_ci,
  `is_active` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `analytic_scripts`
--

INSERT INTO `analytic_scripts` (`id`, `name`, `type`, `script_id`, `script`, `is_active`, `created_at`, `updated_at`) VALUES
(1, 'Meta Pixel', 'meta_pixel', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(2, 'LinkedIn Insight', 'linkedin_insight', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(3, 'TikTok Tag', 'tiktok_tag', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(4, 'Snapchat Tag', 'snapchat_tag', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(5, 'Twitter Tag', 'twitter_tag', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(6, 'Pinterest Tag', 'pinterest_tag', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(7, 'Google Tag Manager', 'google_tag_manager', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(8, 'Google Analytics', 'google_analytics', NULL, NULL, 0, '2025-02-13 08:41:39', '2025-02-13 08:41:39');

-- --------------------------------------------------------

--
-- Table structure for table `attachments`
--

CREATE TABLE `attachments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `attachable_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attachable_id` bigint(20) UNSIGNED NOT NULL,
  `file_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `file_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `storage_disk` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `attributes`
--

CREATE TABLE `attributes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_bids`
--

CREATE TABLE `auction_bids` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `bid_amount` decimal(30,12) DEFAULT '0.000000000000',
  `is_auto_bid` tinyint(1) DEFAULT NULL,
  `is_withdraw_bid` tinyint(4) NOT NULL DEFAULT '0',
  `is_rollback_bid` tinyint(1) NOT NULL DEFAULT '0',
  `bid_time` datetime DEFAULT NULL,
  `claim_start_time` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_bid_logs`
--

CREATE TABLE `auction_bid_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `bid_amount` decimal(30,12) DEFAULT '0.000000000000',
  `previous_highest_bid` decimal(30,12) DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_commission_payments`
--

CREATE TABLE `auction_commission_payments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `owner_id` bigint(20) UNSIGNED DEFAULT NULL,
  `amount` decimal(30,12) DEFAULT NULL,
  `payment_method` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_info` text COLLATE utf8mb4_unicode_ci,
  `payment_status` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_ref` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_edit_histories`
--

CREATE TABLE `auction_edit_histories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `previous_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `meta` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_entry_fees`
--

CREATE TABLE `auction_entry_fees` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` int(11) DEFAULT NULL,
  `fee_amount` decimal(30,12) DEFAULT NULL,
  `currency` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_required` tinyint(1) DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_notifications`
--

CREATE TABLE `auction_notifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `sender_id` bigint(20) UNSIGNED DEFAULT NULL,
  `sender_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receiver_id` bigint(20) UNSIGNED DEFAULT NULL,
  `receiver_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dedupe_key` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message` text COLLATE utf8mb4_unicode_ci,
  `is_read` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_participants`
--

CREATE TABLE `auction_participants` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `entry_fee_paid_status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unpaid',
  `entry_fee_paid_amount` decimal(30,12) DEFAULT '0.000000000000',
  `entry_fee_payment_method` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entry_fee_payment_status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `entry_fee_denied_note` text COLLATE utf8mb4_unicode_ci,
  `joined_at` datetime DEFAULT NULL,
  `transaction_id` bigint(20) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_products`
--

CREATE TABLE `auction_products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_id` bigint(20) UNSIGNED NOT NULL,
  `owner_is_active` tinyint(1) NOT NULL DEFAULT '1',
  `shop_id` bigint(20) UNSIGNED DEFAULT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `details` longtext COLLATE utf8mb4_unicode_ci,
  `slug` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category_id` bigint(20) UNSIGNED NOT NULL,
  `brand_id` bigint(20) UNSIGNED DEFAULT NULL,
  `product_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'physical',
  `item_condition` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `starting_price` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `minimum_increment_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `maximum_decrement_amount` decimal(30,12) DEFAULT NULL,
  `shipping_fee` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `entry_fee_required` tinyint(1) DEFAULT NULL,
  `return_policy` text COLLATE utf8mb4_unicode_ci,
  `thumbnail` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `thumbnail_storage_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `images` text COLLATE utf8mb4_unicode_ci,
  `video_provider` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `youtube_video_url` text COLLATE utf8mb4_unicode_ci,
  `custom_video_url` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `custom_video_url_storage_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `start_time` datetime DEFAULT NULL,
  `end_time` datetime DEFAULT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '0',
  `approval_status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `auction_current_status` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_canceled` tinyint(1) NOT NULL DEFAULT '0',
  `approved_by_admin_id` bigint(20) UNSIGNED DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejected_note` longtext COLLATE utf8mb4_unicode_ci,
  `winner_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `winning_bid_id` bigint(20) UNSIGNED DEFAULT NULL,
  `admin_commission` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_commission_given` tinyint(1) NOT NULL DEFAULT '0',
  `admin_commission_paid` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `total_tax_amount` decimal(30,12) DEFAULT NULL,
  `tax_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_status` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_id` bigint(20) UNSIGNED DEFAULT NULL,
  `shipping_address_info` json DEFAULT NULL,
  `billing_address_id` bigint(20) UNSIGNED DEFAULT NULL,
  `billing_address_info` json DEFAULT NULL,
  `billing_same_as_shipping` tinyint(1) NOT NULL DEFAULT '0',
  `claim_note` text COLLATE utf8mb4_unicode_ci,
  `tracking_url` text COLLATE utf8mb4_unicode_ci,
  `current_highest_bid_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `total_bids` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `total_participants` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `total_views` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `is_relaunched` tinyint(1) NOT NULL DEFAULT '0',
  `relaunch_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `went_live_notified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `effective_price` decimal(30,12) GENERATED ALWAYS AS (greatest(`starting_price`,coalesce(`current_highest_bid_amount`,0))) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_product_tag`
--

CREATE TABLE `auction_product_tag` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` bigint(20) UNSIGNED NOT NULL,
  `tag_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_saved_products`
--

CREATE TABLE `auction_saved_products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_product_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_tags`
--

CREATE TABLE `auction_tags` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tag` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `visit_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_transactions`
--

CREATE TABLE `auction_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `transaction_id` text COLLATE utf8mb4_unicode_ci,
  `auction_product_id` int(11) DEFAULT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `bid_id` bigint(20) UNSIGNED DEFAULT NULL,
  `type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `currency_code` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_method` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_info` json DEFAULT NULL,
  `payment_status` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_ref` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_wallets`
--

CREATE TABLE `auction_wallets` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_id` bigint(20) UNSIGNED NOT NULL,
  `auction_balance` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `withdrawable_balance` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `pending_withdraw` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `withdrawn` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `total_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_wallet_transactions`
--

CREATE TABLE `auction_wallet_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `auction_wallet_id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_id` bigint(20) UNSIGNED NOT NULL,
  `type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `auction_product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `debit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `credit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `auction_balance_after` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `withdrawable_balance_after` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `reference` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `credit_key` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `auction_withdraws`
--

CREATE TABLE `auction_withdraws` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `owner_id` bigint(20) UNSIGNED DEFAULT NULL,
  `auction_product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `amount` decimal(30,12) DEFAULT NULL,
  `commission_amount` decimal(30,12) DEFAULT NULL,
  `withdrawal_method_id` bigint(20) UNSIGNED DEFAULT NULL,
  `withdrawal_method_fields` json DEFAULT NULL,
  `transaction_note` text COLLATE utf8mb4_unicode_ci,
  `request_time` datetime DEFAULT NULL,
  `status` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `authors`
--

CREATE TABLE `authors` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `banners`
--

CREATE TABLE `banners` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `photo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `banner_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `theme` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'default',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `published` int(11) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `resource_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `resource_id` bigint(20) DEFAULT NULL,
  `title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sub_title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `button_text` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `background_color` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `billing_addresses`
--

CREATE TABLE `billing_addresses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) UNSIGNED DEFAULT NULL,
  `contact_person_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `address_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `address` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `city` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `zip` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `country` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `latitude` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `longitude` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `blogs`
--

CREATE TABLE `blogs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `slug` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `readable_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category_id` bigint(20) UNSIGNED DEFAULT NULL,
  `writer` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image_storage_type` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `draft_image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `draft_image_storage_type` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `publish_date` datetime NOT NULL DEFAULT '2025-02-13 14:40:55',
  `is_published` tinyint(4) NOT NULL DEFAULT '0',
  `status` tinyint(4) NOT NULL DEFAULT '0',
  `is_draft` tinyint(4) NOT NULL DEFAULT '0',
  `draft_data` text COLLATE utf8mb4_unicode_ci,
  `click_count` int(11) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `blog_categories`
--

CREATE TABLE `blog_categories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `click_count` int(11) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `blog_seos`
--

CREATE TABLE `blog_seos` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `blog_id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_follow` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_image_index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_archive` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `blog_translations`
--

CREATE TABLE `blog_translations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `translation_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `translation_id` bigint(20) UNSIGNED NOT NULL,
  `locale` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value` text COLLATE utf8mb4_unicode_ci,
  `is_draft` tinyint(4) DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `brands`
--

CREATE TABLE `brands` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `slug` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'def.png',
  `image_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `image_alt_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `builder_setups`
--

CREATE TABLE `builder_setups` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tenant_id` bigint(20) UNSIGNED DEFAULT NULL,
  `sub_tenant_id` bigint(20) UNSIGNED DEFAULT NULL,
  `theme` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'default',
  `group` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'layout-setup, home-page-setup, about-us-page-setup, etc.',
  `key` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'string' COMMENT 'string, boolean, integer, array, json',
  `value` text COLLATE utf8mb4_unicode_ci,
  `is_draft` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `business_pages`
--

CREATE TABLE `business_pages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci,
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `default_status` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `business_pages`
--

INSERT INTO `business_pages` (`id`, `title`, `slug`, `description`, `status`, `default_status`, `created_at`, `updated_at`) VALUES
(1, 'About Us', 'about-us', '<p>this is about us page. hello and hi from about page description..</p>', 1, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(2, 'Terms And Conditions', 'terms-and-conditions', '<p>terms and conditions</p>', 1, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(3, 'Privacy Policy', 'privacy-policy', '<p>my privacy policy</p>\r\n\r\n<p>&nbsp;</p>', 1, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(4, 'Refund Policy', 'refund-policy', '', 1, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(5, 'Return Policy', 'return-policy', '', 1, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(6, 'Cancellation Policy', 'cancellation-policy', '', 1, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(7, 'Shipping Policy', 'shipping-policy', '', 0, 1, '2025-05-11 07:50:11', '2025-05-11 07:50:11');

-- --------------------------------------------------------

--
-- Table structure for table `business_settings`
--

CREATE TABLE `business_settings` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `business_settings`
--

INSERT INTO `business_settings` (`id`, `type`, `value`, `created_at`, `updated_at`) VALUES
(1, 'system_default_currency', '1', '2020-10-11 07:43:44', '2021-06-04 18:25:29'),
(2, 'language', '[{\"id\":\"1\",\"name\":\"english\",\"code\":\"en\",\"status\":1,\"default\":true}]', '2020-10-11 07:53:02', '2023-10-13 11:34:53'),
(3, 'mail_config', '{\"status\":0,\"name\":\"demo\",\"host\":\"mail.demo.com\",\"driver\":\"SMTP\",\"port\":\"587\",\"username\":\"info@demo.com\",\"email_id\":\"info@demo.com\",\"encryption\":\"TLS\",\"password\":\"demo\"}', '2020-10-12 10:29:18', '2021-07-06 12:32:01'),
(4, 'cash_on_delivery', '{\"status\":\"1\"}', NULL, '2021-05-25 21:21:15'),
(6, 'ssl_commerz_payment', '{\"status\":\"0\",\"environment\":\"sandbox\",\"store_id\":\"\",\"store_password\":\"\"}', '2020-11-09 08:36:51', '2023-01-10 05:51:56'),
(10, 'company_phone', '+8801000000000', NULL, '2020-12-08 14:15:01'),
(11, 'company_name', '', NULL, '2021-02-27 18:11:53'),
(12, 'company_web_logo', '2021-05-25-60ad1b313a9d4.png', NULL, '2021-05-25 21:43:45'),
(13, 'company_mobile_logo', '2021-02-20-6030c88c91911.png', NULL, '2021-02-20 14:30:04'),
(16, 'sms_nexmo', '{\"status\":\"0\",\"nexmo_key\":\"custo5cc042f7abf4c\",\"nexmo_secret\":\"custo5cc042f7abf4c@ssl\"}', NULL, NULL),
(17, 'company_email', 'Copy@6amtech.com', NULL, '2021-03-15 12:29:51'),
(18, 'colors', '{\"primary\":\"#1b7fed\",\"secondary\":\"black\",\"primary_light\":\"#CFDFFB\"}', '2020-10-11 13:53:02', '2026-11-25 03:19:07'),
(19, 'company_footer_logo', '2021-02-20-6030c8a02a5f9.png', NULL, '2021-02-20 14:30:24'),
(20, 'company_copyright_text', 'CopyRight 6amTech@2021', NULL, '2021-03-15 12:30:47'),
(21, 'download_app_apple_store', '{\"status\":\"1\",\"link\":\"https:\\/\\/www.target.com\\/s\\/apple+store++now?ref=tgt_adv_XS000000&AFID=msn&fndsrc=tgtao&DFA=71700000012505188&CPNG=Electronics_Portable+Computers&adgroup=Portable+Computers&LID=700000001176246&LNM=apple+store+near+me+now&MT=b&network=s&device=c&location=12&targetid=kwd-81913773633608:loc-12&ds_rl=1246978&ds_rl=1248099&gclsrc=ds\"}', NULL, '2020-12-08 12:54:53'),
(22, 'download_app_google_store', '{\"status\":\"1\",\"link\":\"https:\\/\\/play.google.com\\/store?hl=en_US&gl=US\"}', NULL, '2020-12-08 12:54:48'),
(23, 'company_fav_icon', '2021-03-02-603df1634614f.png', '2020-10-11 13:53:02', '2021-03-02 14:03:48'),
(24, 'fcm_topic', '', NULL, NULL),
(25, 'fcm_project_id', '', NULL, NULL),
(26, 'push_notification_key', 'Put your firebase server key here.', NULL, NULL),
(27, 'order_pending_message', '{\"status\":\"1\",\"message\":\"order pen message\"}', NULL, NULL),
(28, 'order_confirmation_msg', '{\"status\":\"1\",\"message\":\"Order con Message\"}', NULL, NULL),
(29, 'order_processing_message', '{\"status\":\"1\",\"message\":\"Order pro Message\"}', NULL, NULL),
(30, 'out_for_delivery_message', '{\"status\":\"1\",\"message\":\"Order ouut Message\"}', NULL, NULL),
(31, 'order_delivered_message', '{\"status\":\"1\",\"message\":\"Order del Message\"}', NULL, NULL),
(33, 'sales_commission', '0', NULL, '2021-06-11 18:13:13'),
(34, 'seller_registration', '1', NULL, '2021-06-04 21:02:48'),
(35, 'pnc_language', '[\"en\"]', NULL, NULL),
(36, 'order_returned_message', '{\"status\":\"1\",\"message\":\"Order hh Message\"}', NULL, NULL),
(37, 'order_failed_message', '{\"status\":null,\"message\":\"Order fa Message\"}', NULL, NULL),
(40, 'delivery_boy_assign_message', '{\"status\":0,\"message\":\"\"}', NULL, NULL),
(41, 'delivery_boy_start_message', '{\"status\":0,\"message\":\"\"}', NULL, NULL),
(42, 'delivery_boy_delivered_message', '{\"status\":0,\"message\":\"\"}', NULL, NULL),
(43, 'terms_and_conditions', '', NULL, NULL),
(44, 'minimum_order_value', '1', NULL, NULL),
(48, 'currency_model', 'single_currency', NULL, NULL),
(49, 'social_login', '[{\"login_medium\":\"google\",\"client_id\":\"\",\"client_secret\":\"\",\"status\":1},{\"login_medium\":\"facebook\",\"client_id\":\"\",\"client_secret\":\"\",\"status\":1}]', NULL, '2026-11-25 03:19:07'),
(50, 'digital_payment', '{\"status\":\"1\"}', NULL, NULL),
(51, 'phone_verification', '0', NULL, NULL),
(52, 'email_verification', '0', NULL, NULL),
(53, 'order_verification', '0', NULL, NULL),
(54, 'country_code', 'BD', NULL, NULL),
(55, 'pagination_limit', '10', NULL, NULL),
(56, 'shipping_method', 'inhouse_shipping', NULL, NULL),
(59, 'forgot_password_verification', 'email', NULL, NULL),
(61, 'stock_limit', '10', NULL, NULL),
(64, 'announcement', '{\"status\":null,\"color\":null,\"text_color\":null,\"announcement\":null}', NULL, NULL),
(65, 'fawry_pay', '{\"status\":0,\"merchant_code\":\"\",\"security_key\":\"\"}', NULL, '2022-01-18 09:46:30'),
(66, 'recaptcha', '{\"status\":0,\"site_key\":\"\",\"secret_key\":\"\"}', NULL, '2022-01-18 09:46:30'),
(67, 'seller_pos', '0', NULL, NULL),
(70, 'refund_day_limit', '0', NULL, NULL),
(71, 'business_mode', 'multi', NULL, NULL),
(72, 'mail_config_sendgrid', '{\"status\":0,\"name\":\"\",\"host\":\"\",\"driver\":\"\",\"port\":\"\",\"username\":\"\",\"email_id\":\"\",\"encryption\":\"\",\"password\":\"\"}', NULL, NULL),
(73, 'decimal_point_settings', '2', NULL, NULL),
(74, 'shop_address', '', NULL, NULL),
(75, 'billing_input_by_customer', '1', NULL, NULL),
(76, 'wallet_status', '0', NULL, NULL),
(77, 'loyalty_point_status', '0', NULL, NULL),
(78, 'wallet_add_refund', '0', NULL, NULL),
(79, 'loyalty_point_exchange_rate', '0', NULL, NULL),
(80, 'loyalty_point_item_purchase_point', '0', NULL, NULL),
(81, 'loyalty_point_minimum_point', '0', NULL, NULL),
(82, 'minimum_order_limit', '1', NULL, NULL),
(83, 'product_brand', '1', NULL, NULL),
(84, 'digital_product', '1', NULL, NULL),
(85, 'delivery_boy_expected_delivery_date_message', '{\"status\":0,\"message\":\"\"}', NULL, NULL),
(86, 'order_canceled', '{\"status\":0,\"message\":\"\"}', NULL, NULL),
(90, 'offline_payment', '{\"status\":0}', NULL, '2023-03-04 06:25:36'),
(91, 'temporary_close', '{\"status\":0}', NULL, '2023-03-04 06:25:36'),
(92, 'vacation_add', '{\"status\":0,\"vacation_start_date\":null,\"vacation_end_date\":null,\"vacation_note\":null}', NULL, '2023-03-04 06:25:36'),
(93, 'cookie_setting', '{\"status\":0,\"cookie_text\":null}', NULL, '2023-03-04 06:25:36'),
(94, 'maximum_otp_hit', '0', NULL, '2023-06-13 13:04:49'),
(95, 'otp_resend_time', '0', NULL, '2023-06-13 13:04:49'),
(96, 'temporary_block_time', '0', NULL, '2023-06-13 13:04:49'),
(97, 'maximum_login_hit', '0', NULL, '2023-06-13 13:04:49'),
(98, 'temporary_login_block_time', '0', NULL, '2023-06-13 13:04:49'),
(104, 'apple_login', '[{\"login_medium\":\"apple\",\"client_id\":\"\",\"client_secret\":\"\",\"status\":1,\"team_id\":\"\",\"key_id\":\"\",\"service_file\":\"\",\"redirect_url\":\"\"}]', NULL, '2026-11-25 03:19:07'),
(105, 'ref_earning_status', '0', NULL, '2023-10-13 05:34:53'),
(106, 'ref_earning_exchange_rate', '0', NULL, '2023-10-13 05:34:53'),
(107, 'guest_checkout', '0', NULL, '2023-10-13 11:34:53'),
(108, 'minimum_order_amount', '0', NULL, '2023-10-13 11:34:53'),
(109, 'minimum_order_amount_by_seller', '0', NULL, '2023-10-13 11:34:53'),
(110, 'minimum_order_amount_status', '0', NULL, '2023-10-13 11:34:53'),
(111, 'admin_login_url', 'admin', NULL, '2023-10-13 11:34:53'),
(112, 'employee_login_url', 'employee', NULL, '2023-10-13 11:34:53'),
(113, 'free_delivery_status', '0', NULL, '2023-10-13 11:34:53'),
(114, 'free_delivery_responsibility', 'admin', NULL, '2023-10-13 11:34:53'),
(115, 'free_delivery_over_amount', '0', NULL, '2023-10-13 11:34:53'),
(116, 'free_delivery_over_amount_seller', '0', NULL, '2023-10-13 11:34:53'),
(117, 'add_funds_to_wallet', '0', NULL, '2023-10-13 11:34:53'),
(118, 'minimum_add_fund_amount', '0', NULL, '2023-10-13 11:34:53'),
(119, 'maximum_add_fund_amount', '0', NULL, '2023-10-13 11:34:53'),
(120, 'user_app_version_control', '{\"for_android\":{\"status\":1,\"version\":\"14.1\",\"link\":\"\"},\"for_ios\":{\"status\":1,\"version\":\"14.1\",\"link\":\"\"}}', NULL, '2023-10-13 11:34:53'),
(121, 'seller_app_version_control', '{\"for_android\":{\"status\":1,\"version\":\"14.1\",\"link\":\"\"},\"for_ios\":{\"status\":1,\"version\":\"14.1\",\"link\":\"\"}}', NULL, '2023-10-13 11:34:53'),
(122, 'delivery_man_app_version_control', '{\"for_android\":{\"status\":1,\"version\":\"4.1\",\"link\":\"\"},\"for_ios\":{\"status\":1,\"version\":\"4.1\",\"link\":\"\"}}', NULL, '2023-10-13 11:34:53'),
(123, 'whatsapp', '{\"status\":1,\"phone\":\"00000000000\"}', NULL, '2023-10-13 11:34:53'),
(124, 'currency_symbol_position', 'left', NULL, '2023-10-13 11:34:53'),
(148, 'company_reliability', '[{\"item\":\"delivery_info\",\"title\":\"Fast Delivery all across the country\",\"image\":\"\",\"status\":1},{\"item\":\"safe_payment\",\"title\":\"Safe Payment\",\"image\":\"\",\"status\":1},{\"item\":\"return_policy\",\"title\":\"7 Days Return Policy\",\"image\":\"\",\"status\":1},{\"item\":\"authentic_product\",\"title\":\"100% Authentic Products\",\"image\":\"\",\"status\":1}]', NULL, NULL),
(149, 'react_setup', '{\"status\":0,\"react_license_code\":\"\",\"react_domain\":\"\",\"react_platform\":\"\"}', NULL, '2024-01-09 04:05:15'),
(150, 'app_activation', '{\"software_id\":\"\",\"is_active\":0}', NULL, '2024-01-09 04:05:15'),
(151, 'shop_banner', '', NULL, '2023-10-13 11:34:53'),
(152, 'map_api_status', '1', NULL, '2024-03-27 03:12:32'),
(153, 'vendor_registration_header', '{\"title\":\"Vendor Registration\",\"sub_title\":\"Create your own store.Already have store?\",\"image\":\"\"}', NULL, NULL),
(154, 'vendor_registration_sell_with_us', '{\"title\":\"Why Sell With Us\",\"sub_title\":\"Boost your sales! Join us for a seamless, profitable experience with vast buyer reach and top-notch support. Sell smarter today!\",\"image\":\"\"}', NULL, NULL),
(155, 'download_vendor_app', '{\"title\":\"Download Free Vendor App\",\"sub_title\":\"Download our free seller app and start reaching millions of buyers on the go! Easy setup, manage listings, and boost sales anywhere.\",\"image\":null,\"download_google_app\":null,\"download_google_app_status\":0,\"download_apple_app\":null,\"download_apple_app_status\":0}', NULL, NULL),
(156, 'business_process_main_section', '{\"title\":\"3 Easy Steps To Start Selling\",\"sub_title\":\"Start selling quickly! Register, upload your products with detailed info and images, and reach millions of buyers instantly.\",\"image\":\"\"}', NULL, NULL),
(157, 'business_process_step', '[{\"title\":\"Get Registered\",\"description\":\"Sign up easily and create your seller account in just a few minutes. It fast and simple to get started.\",\"image\":\"\"},{\"title\":\"Upload Products\",\"description\":\"List your products with detailed descriptions and high-quality images to attract more buyers effortlessly.\",\"image\":\"\"},{\"title\":\"Start Selling\",\"description\":\"Go live and start reaching millions of potential buyers immediately. Watch your sales grow with our vast audience.\",\"image\":\"\"}]', NULL, NULL),
(158, 'brand_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(159, 'category_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(160, 'vendor_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(161, 'flash_deal_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(162, 'featured_product_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(163, 'feature_deal_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(164, 'new_arrival_product_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(165, 'top_vendor_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(166, 'category_wise_product_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(167, 'top_rated_product_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(168, 'best_selling_product_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(169, 'searched_product_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(170, 'vendor_product_list_priority', '', '2024-05-18 10:57:03', '2024-05-18 10:57:03'),
(171, 'storage_connection_type', 'public', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(172, 'google_search_console_code', '', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(173, 'bing_webmaster_code', '', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(174, 'baidu_webmaster_code', '', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(175, 'yandex_webmaster_code', '', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(176, 'firebase_otp_verification', '{\"status\":0,\"web_api_key\":\"\"}', '2024-09-24 07:52:17', '2026-11-25 03:19:07'),
(177, 'maintenance_system_setup', '{\"user_app\":0,\"user_website\":0,\"vendor_app\":0,\"deliveryman_app\":0,\"vendor_panel\":0}', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(178, 'maintenance_duration_setup', '{\"maintenance_duration\":\"until_change\",\"start_date\":null,\"end_date\":null}', NULL, NULL),
(179, 'maintenance_message_setup', '{\"business_number\":1,\"business_email\":1,\"maintenance_message\":\"We are Working On Something Special\",\"message_body\":\"We apologize for any inconvenience. For immediate assistance, please contact with our support team\"}', NULL, NULL),
(181, 'vendor_forgot_password_method', 'phone', '2024-10-27 08:14:24', '2024-10-27 08:14:24'),
(182, 'deliveryman_forgot_password_method', 'phone', '2024-10-27 08:14:24', '2024-10-27 08:14:24'),
(183, 'stock_clearance_product_list_priority', '{\"custom_sorting_status\":0,\"sort_by\":\"latest_created\",\"out_of_stock_product\":\"hide\",\"temporary_close_sorting\":\"desc\"}', '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(184, 'stock_clearance_vendor_priority', '', '2025-02-13 08:41:39', '2025-02-13 08:41:39'),
(185, 'setup_guide_requirements_for_admin', '{\"general_setup\":0,\"shipping_method\":0,\"language_setup\":0,\"currency_setup\":0,\"customer_login\":0,\"google_map_apis\":0,\"notification_configuration\":0,\"digital_payment_setup\":0,\"offline_payment_setup\":0,\"category_setup\":0,\"brand_setup\":0,\"inhouse_shop_setup\":0,\"add_new_product\":0}', '2025-05-11 07:50:11', '2025-05-11 07:50:11'),
(190, 'loyalty_point_for_each_order', '0', '2025-07-16 09:12:47', '2025-07-16 09:12:47'),
(215, 'vendor_can_edit_order', '0', '2026-02-17 03:36:26', '2026-02-17 03:36:26'),
(224, 'auction_feature_status', '0', '2026-06-16 10:16:42', '2026-06-16 10:16:42'),
(225, 'auction_commission_percentage', '0', '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(226, 'auction_entry_fee_amount_status', '0', '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(227, 'auction_entry_fee_amount_value', '0', '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(228, 'auction_expired_visibility_duration', '{\"status\":0,\"value\":0,\"unit\":\"day\"}', '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(229, 'auction_upcoming_visibility_duration', '{\"status\":0,\"value\":0,\"unit\":\"day\"}', '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(230, 'auction_winner_claim_time_limit', '{\"status\":0,\"value\":0,\"unit\":\"day\"}', '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(231, 'payment_gateway_guard_installed_at', '2026-11-25 09:18:28', '2026-11-25 03:18:28', '2026-11-25 03:18:28'),
(232, 'auction_wallet_started_at', '2026-11-25 09:18:30', '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(233, 'customer_forgot_password_method', 'phone', '2026-11-25 03:18:32', '2026-11-25 03:18:32'),
(238, 'auction_announcement', '{\"status\":0,\"color\":null,\"text_color\":null,\"announcement\":null}', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(239, 'wholesale_feature_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(240, 'wholesale_vendor_wise_commission_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(241, 'wholesale_billing_address_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(242, 'wholesale_vendor_can_reply_review', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(243, 'wholesale_vendor_minimum_order_amount_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(244, 'wholesale_show_brand', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(245, 'wholesale_product_shipping_cost_approval', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(246, 'wholesale_order_delivery_verification', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(247, 'wholesale_vendor_can_set_minimum_order_amount', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(248, 'wholesale_free_delivery_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(249, 'wholesale_wallet_add_refund', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(250, 'auction_billing_address_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(251, 'auction_vendor_wise_commission_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(252, 'retail_vendor_wise_commission_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(253, 'vendor_verified_badge_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(254, 'in_house_shop_verified_badge_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(255, 'wholesale_commission', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(256, 'wholesale_stock_limit', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(257, 'wholesale_free_delivery_over_amount_seller', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(258, 'wholesale_refund_day_limit', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(259, 'wholesale_free_delivery_over_amount', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(260, 'wholesale_temporary_close', '{\"status\":0}', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(261, 'auction_temporary_close', '{\"status\":0}', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(262, 'wholesale_announcement', '{\"status\":0,\"color\":null,\"text_color\":null,\"announcement\":null}', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(263, 'wholesale_shipping_method', 'inhouse_shipping', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(264, 'wholesale_free_delivery_responsibility', 'admin', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(265, 'otp_expiry_time', '300', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(266, 'new_product_approval', '1', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(267, 'wholesale_new_product_approval', '1', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(268, 'wholesale_third_party_delivery_service', '1', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(269, 'wholesale_vendor_delivery_partner_setup', '1', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(270, 'inhouse_free_delivery_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(271, 'wholesale_inhouse_free_delivery_status', '0', '2026-11-25 03:19:07', '2026-11-25 03:19:07');

-- --------------------------------------------------------

--
-- Table structure for table `cache_locks`
--

CREATE TABLE `cache_locks` (
  `key` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expiration` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `campaigns`
--

CREATE TABLE `campaigns` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'wholesale',
  `title` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `image` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `min_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `max_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `start_date` datetime NOT NULL,
  `end_date` datetime NOT NULL,
  `daily_start_time` time DEFAULT NULL,
  `daily_end_time` time DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `campaign_shops`
--

CREATE TABLE `campaign_shops` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `campaign_id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `deny_note` text COLLATE utf8mb4_unicode_ci,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `joined_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `campaign_shop_products`
--

CREATE TABLE `campaign_shop_products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `campaign_shop_id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `carts`
--

CREATE TABLE `carts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `campaign_id` bigint(20) UNSIGNED DEFAULT NULL,
  `customer_id` bigint(20) DEFAULT NULL,
  `cart_group_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `product_id` bigint(20) DEFAULT NULL,
  `product_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'physical',
  `digital_product_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `color` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `choices` text COLLATE utf8mb4_unicode_ci,
  `variations` text COLLATE utf8mb4_unicode_ci,
  `variant` text COLLATE utf8mb4_unicode_ci,
  `quantity` int(11) NOT NULL DEFAULT '1',
  `price` decimal(30,12) NOT NULL DEFAULT '1.000000000000',
  `tax` decimal(30,12) DEFAULT '1.000000000000',
  `discount` decimal(30,12) NOT NULL DEFAULT '1.000000000000',
  `tax_model` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'exclude',
  `is_checked` tinyint(1) NOT NULL DEFAULT '0',
  `slug` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `thumbnail` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `seller_id` bigint(20) DEFAULT NULL,
  `seller_is` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `shop_info` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_cost` decimal(30,12) DEFAULT NULL,
  `shipping_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_guest` tinyint(4) NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `cart_shippings`
--

CREATE TABLE `cart_shippings` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `cart_group_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_method_id` bigint(20) DEFAULT NULL,
  `shipping_cost` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `categories`
--

CREATE TABLE `categories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `icon` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `icon_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `parent_id` int(11) NOT NULL,
  `position` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `home_status` tinyint(1) NOT NULL DEFAULT '0',
  `auction_home_status` tinyint(1) NOT NULL DEFAULT '0',
  `priority` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `category_shipping_costs`
--

CREATE TABLE `category_shipping_costs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED DEFAULT NULL,
  `category_id` bigint(20) UNSIGNED DEFAULT NULL,
  `cost` decimal(30,12) DEFAULT NULL,
  `multiply_qty` tinyint(1) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `context` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chattings`
--

CREATE TABLE `chattings` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `user_id` bigint(20) DEFAULT NULL,
  `seller_id` bigint(20) DEFAULT NULL,
  `admin_id` bigint(20) DEFAULT NULL,
  `delivery_man_id` bigint(20) DEFAULT NULL,
  `message` text COLLATE utf8mb4_unicode_ci,
  `attachment` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `sent_by_customer` tinyint(1) NOT NULL DEFAULT '0',
  `sent_by_seller` tinyint(1) NOT NULL DEFAULT '0',
  `sent_by_admin` tinyint(1) DEFAULT NULL,
  `sent_by_delivery_man` tinyint(1) DEFAULT NULL,
  `seen_by_customer` tinyint(1) NOT NULL DEFAULT '1',
  `seen_by_seller` tinyint(1) NOT NULL DEFAULT '1',
  `seen_by_admin` tinyint(1) DEFAULT NULL,
  `seen_by_delivery_man` tinyint(1) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `notification_receiver` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'admin, seller, customer, deliveryman',
  `seen_notification` tinyint(1) DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `shop_id` bigint(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `colors`
--

CREATE TABLE `colors` (
  `id` int(11) NOT NULL,
  `name` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `code` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `colors`
--

INSERT INTO `colors` (`id`, `name`, `code`, `created_at`, `updated_at`) VALUES
(1, 'IndianRed', '#CD5C5C', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(2, 'LightCoral', '#F08080', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(3, 'Salmon', '#FA8072', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(4, 'DarkSalmon', '#E9967A', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(5, 'LightSalmon', '#FFA07A', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(6, 'Crimson', '#DC143C', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(7, 'Red', '#FF0000', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(8, 'FireBrick', '#B22222', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(9, 'DarkRed', '#8B0000', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(10, 'Pink', '#FFC0CB', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(11, 'LightPink', '#FFB6C1', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(12, 'HotPink', '#FF69B4', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(13, 'DeepPink', '#FF1493', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(14, 'MediumVioletRed', '#C71585', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(15, 'PaleVioletRed', '#DB7093', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(17, 'Coral', '#FF7F50', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(18, 'Tomato', '#FF6347', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(19, 'OrangeRed', '#FF4500', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(20, 'DarkOrange', '#FF8C00', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(21, 'Orange', '#FFA500', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(22, 'Gold', '#FFD700', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(23, 'Yellow', '#FFFF00', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(24, 'LightYellow', '#FFFFE0', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(25, 'LemonChiffon', '#FFFACD', '2018-11-05 02:12:26', '2018-11-05 02:12:26'),
(26, 'LightGoldenrodYellow', '#FAFAD2', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(27, 'PapayaWhip', '#FFEFD5', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(28, 'Moccasin', '#FFE4B5', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(29, 'PeachPuff', '#FFDAB9', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(30, 'PaleGoldenrod', '#EEE8AA', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(31, 'Khaki', '#F0E68C', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(32, 'DarkKhaki', '#BDB76B', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(33, 'Lavender', '#E6E6FA', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(34, 'Thistle', '#D8BFD8', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(35, 'Plum', '#DDA0DD', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(36, 'Violet', '#EE82EE', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(37, 'Orchid', '#DA70D6', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(39, 'Magenta', '#FF00FF', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(40, 'MediumOrchid', '#BA55D3', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(41, 'MediumPurple', '#9370DB', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(42, 'Amethyst', '#9966CC', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(43, 'BlueViolet', '#8A2BE2', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(44, 'DarkViolet', '#9400D3', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(45, 'DarkOrchid', '#9932CC', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(46, 'DarkMagenta', '#8B008B', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(47, 'Purple', '#800080', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(48, 'Indigo', '#4B0082', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(49, 'SlateBlue', '#6A5ACD', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(50, 'DarkSlateBlue', '#483D8B', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(51, 'MediumSlateBlue', '#7B68EE', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(52, 'GreenYellow', '#ADFF2F', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(53, 'Chartreuse', '#7FFF00', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(54, 'LawnGreen', '#7CFC00', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(55, 'Lime', '#00FF00', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(56, 'LimeGreen', '#32CD32', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(57, 'PaleGreen', '#98FB98', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(58, 'LightGreen', '#90EE90', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(59, 'MediumSpringGreen', '#00FA9A', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(60, 'SpringGreen', '#00FF7F', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(61, 'MediumSeaGreen', '#3CB371', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(62, 'SeaGreen', '#2E8B57', '2018-11-05 02:12:27', '2018-11-05 02:12:27'),
(63, 'ForestGreen', '#228B22', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(64, 'Green', '#008000', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(65, 'DarkGreen', '#006400', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(66, 'YellowGreen', '#9ACD32', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(67, 'OliveDrab', '#6B8E23', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(68, 'Olive', '#808000', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(69, 'DarkOliveGreen', '#556B2F', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(70, 'MediumAquamarine', '#66CDAA', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(71, 'DarkSeaGreen', '#8FBC8F', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(72, 'LightSeaGreen', '#20B2AA', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(73, 'DarkCyan', '#008B8B', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(74, 'Teal', '#008080', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(75, 'Aqua', '#00FFFF', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(77, 'LightCyan', '#E0FFFF', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(78, 'PaleTurquoise', '#AFEEEE', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(79, 'Aquamarine', '#7FFFD4', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(80, 'Turquoise', '#40E0D0', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(81, 'MediumTurquoise', '#48D1CC', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(82, 'DarkTurquoise', '#00CED1', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(83, 'CadetBlue', '#5F9EA0', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(84, 'SteelBlue', '#4682B4', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(85, 'LightSteelBlue', '#B0C4DE', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(86, 'PowderBlue', '#B0E0E6', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(87, 'LightBlue', '#ADD8E6', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(88, 'SkyBlue', '#87CEEB', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(89, 'LightSkyBlue', '#87CEFA', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(90, 'DeepSkyBlue', '#00BFFF', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(91, 'DodgerBlue', '#1E90FF', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(92, 'CornflowerBlue', '#6495ED', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(94, 'RoyalBlue', '#4169E1', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(95, 'Blue', '#0000FF', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(96, 'MediumBlue', '#0000CD', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(97, 'DarkBlue', '#00008B', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(98, 'Navy', '#000080', '2018-11-05 02:12:28', '2018-11-05 02:12:28'),
(99, 'MidnightBlue', '#191970', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(100, 'Cornsilk', '#FFF8DC', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(101, 'BlanchedAlmond', '#FFEBCD', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(102, 'Bisque', '#FFE4C4', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(103, 'NavajoWhite', '#FFDEAD', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(104, 'Wheat', '#F5DEB3', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(105, 'BurlyWood', '#DEB887', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(106, 'Tan', '#D2B48C', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(107, 'RosyBrown', '#BC8F8F', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(108, 'SandyBrown', '#F4A460', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(109, 'Goldenrod', '#DAA520', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(110, 'DarkGoldenrod', '#B8860B', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(111, 'Peru', '#CD853F', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(112, 'Chocolate', '#D2691E', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(113, 'SaddleBrown', '#8B4513', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(114, 'Sienna', '#A0522D', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(115, 'Brown', '#A52A2A', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(116, 'Maroon', '#800000', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(117, 'White', '#FFFFFF', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(118, 'Snow', '#FFFAFA', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(119, 'Honeydew', '#F0FFF0', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(120, 'MintCream', '#F5FFFA', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(121, 'Azure', '#F0FFFF', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(122, 'AliceBlue', '#F0F8FF', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(123, 'GhostWhite', '#F8F8FF', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(124, 'WhiteSmoke', '#F5F5F5', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(125, 'Seashell', '#FFF5EE', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(126, 'Beige', '#F5F5DC', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(127, 'OldLace', '#FDF5E6', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(128, 'FloralWhite', '#FFFAF0', '2018-11-05 02:12:29', '2018-11-05 02:12:29'),
(129, 'Ivory', '#FFFFF0', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(130, 'AntiqueWhite', '#FAEBD7', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(131, 'Linen', '#FAF0E6', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(132, 'LavenderBlush', '#FFF0F5', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(133, 'MistyRose', '#FFE4E1', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(134, 'Gainsboro', '#DCDCDC', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(135, 'LightGrey', '#D3D3D3', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(136, 'Silver', '#C0C0C0', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(137, 'DarkGray', '#A9A9A9', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(138, 'Gray', '#808080', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(139, 'DimGray', '#696969', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(140, 'LightSlateGray', '#778899', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(141, 'SlateGray', '#708090', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(142, 'DarkSlateGray', '#2F4F4F', '2018-11-05 02:12:30', '2018-11-05 02:12:30'),
(143, 'Black', '#000000', '2018-11-05 02:12:30', '2018-11-05 02:12:30');

-- --------------------------------------------------------

--
-- Table structure for table `contacts`
--

CREATE TABLE `contacts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mobile_number` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `seen` tinyint(1) NOT NULL DEFAULT '0',
  `feedback` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `reply` longtext COLLATE utf8mb4_unicode_ci
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `coupons`
--

CREATE TABLE `coupons` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `added_by` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `coupon_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `coupon_bearer` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'inhouse',
  `seller_id` bigint(20) DEFAULT NULL COMMENT 'NULL=in-house, 0=all seller',
  `customer_id` bigint(20) DEFAULT NULL COMMENT '0 = all customer',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `code` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `expire_date` date DEFAULT NULL,
  `min_purchase` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `max_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount_type` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'percentage',
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `limit` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `courier_provider_addresses`
--

CREATE TABLE `courier_provider_addresses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'platform',
  `owner_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `provider` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `environment` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `address_hash` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `remote_address_id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `courier_provider_settings`
--

CREATE TABLE `courier_provider_settings` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'platform',
  `owner_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `provider` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '0',
  `credentials` text COLLATE utf8mb4_unicode_ci,
  `settings` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `courier_shipments`
--

CREATE TABLE `courier_shipments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'platform',
  `owner_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `provider` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `consignment_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `host_order_reference` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tracking_code` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `superseded_at` timestamp NULL DEFAULT NULL,
  `manual_cancel_required_at` timestamp NULL DEFAULT NULL,
  `delivery_fee` decimal(30,12) DEFAULT NULL,
  `cod_amount` decimal(30,12) DEFAULT NULL,
  `cod_remitted_amount` decimal(30,12) DEFAULT NULL,
  `cod_remitted_at` timestamp NULL DEFAULT NULL,
  `payload` json DEFAULT NULL,
  `dispatch_details` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `courier_tracking_events`
--

CREATE TABLE `courier_tracking_events` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `courier_shipment_id` bigint(20) UNSIGNED NOT NULL,
  `status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `location` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `occurred_at` timestamp NULL DEFAULT NULL,
  `payload` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `courier_webhook_logs`
--

CREATE TABLE `courier_webhook_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `provider` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `consignment_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `verified` tinyint(1) NOT NULL DEFAULT '0',
  `headers` json DEFAULT NULL,
  `payload` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `currencies`
--

CREATE TABLE `currencies` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `symbol` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `exchange_rate` decimal(30,12) NOT NULL DEFAULT '1.000000000000',
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `currencies`
--

INSERT INTO `currencies` (`id`, `name`, `symbol`, `code`, `exchange_rate`, `status`, `created_at`, `updated_at`) VALUES
(1, 'USD', '$', 'USD', 1.000000000000, 1, NULL, '2021-06-27 13:39:37'),
(2, 'BDT', '৳', 'BDT', 84.000000000000, 1, NULL, '2021-07-06 11:52:58'),
(3, 'Indian Rupi', '₹', 'INR', 60.000000000000, 1, '2020-10-15 17:23:04', '2021-06-04 18:26:38'),
(4, 'Euro', '€', 'EUR', 100.000000000000, 1, '2021-05-25 21:00:23', '2021-06-04 18:25:29'),
(5, 'YEN', '¥', 'JPY', 110.000000000000, 1, '2021-06-10 22:08:31', '2021-06-26 14:21:10'),
(6, 'Ringgit', 'RM', 'MYR', 4.160000000000, 1, '2021-07-03 11:08:33', '2021-07-03 11:10:37'),
(7, 'Rand', 'R', 'ZAR', 14.260000000000, 1, '2021-07-03 11:12:38', '2021-07-03 11:12:42');

-- --------------------------------------------------------

--
-- Table structure for table `customer_searches`
--

CREATE TABLE `customer_searches` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) UNSIGNED NOT NULL,
  `is_guest` tinyint(1) NOT NULL DEFAULT '0',
  `keyword` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tag_ids` json DEFAULT NULL,
  `search_count` int(10) UNSIGNED NOT NULL DEFAULT '1',
  `searched_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `deal_of_the_days`
--

CREATE TABLE `deal_of_the_days` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `product_id` bigint(20) DEFAULT NULL,
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount_type` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'amount',
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `deliveryman_notifications`
--

CREATE TABLE `deliveryman_notifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `delivery_man_id` bigint(20) NOT NULL,
  `order_id` bigint(20) NOT NULL,
  `description` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `deliveryman_wallets`
--

CREATE TABLE `deliveryman_wallets` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `delivery_man_id` bigint(20) NOT NULL,
  `current_balance` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `cash_in_hand` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `pending_withdraw` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `total_withdraw` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `delivery_country_codes`
--

CREATE TABLE `delivery_country_codes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `country_code` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `delivery_histories`
--

CREATE TABLE `delivery_histories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) DEFAULT NULL,
  `deliveryman_id` bigint(20) DEFAULT NULL,
  `time` datetime DEFAULT NULL,
  `longitude` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `latitude` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `location` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Stand-in structure for view `delivery_man_transactions`
-- (See below for the actual view)
--
CREATE TABLE `delivery_man_transactions` (
`id` bigint(20) unsigned
,`delivery_man_id` bigint(21) unsigned
,`user_id` bigint(21) unsigned
,`user_type` longtext
,`transaction_id` longtext
,`debit` decimal(30,12)
,`credit` decimal(30,12)
,`transaction_type` varchar(12)
,`balance` decimal(53,12)
,`created_at` datetime
,`updated_at` datetime
);

-- --------------------------------------------------------

--
-- Table structure for table `delivery_men`
--

CREATE TABLE `delivery_men` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) DEFAULT NULL,
  `f_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `l_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `address` text COLLATE utf8mb4_unicode_ci,
  `country_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `full_phone` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `identity_number` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `identity_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `identity_image` text COLLATE utf8mb4_unicode_ci,
  `image` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bank_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `branch` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `account_no` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `holder_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `is_online` tinyint(4) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `auth_token` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `auth_token_expires_at` datetime DEFAULT NULL,
  `fcm_token` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `app_language` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `delivery_zip_codes`
--

CREATE TABLE `delivery_zip_codes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `zipcode` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `digital_product_authors`
--

CREATE TABLE `digital_product_authors` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `author_id` int(11) NOT NULL,
  `product_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `digital_product_otp_verifications`
--

CREATE TABLE `digital_product_otp_verifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_details_id` bigint(20) UNSIGNED DEFAULT NULL,
  `identity` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `otp_hit_count` tinyint(4) NOT NULL DEFAULT '0',
  `is_temp_blocked` tinyint(1) NOT NULL DEFAULT '0',
  `temp_block_time` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `digital_product_publishing_houses`
--

CREATE TABLE `digital_product_publishing_houses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `publishing_house_id` int(11) NOT NULL,
  `product_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `digital_product_variations`
--

CREATE TABLE `digital_product_variations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `variant_key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sku` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `price` decimal(30,12) DEFAULT NULL,
  `file` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `email_templates`
--

CREATE TABLE `email_templates` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `template_name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_design_name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `body` text COLLATE utf8mb4_unicode_ci,
  `banner_image` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `logo` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `button_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `button_url` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `footer_text` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `copyright_text` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pages` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `social_media` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `hide_field` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `button_content_status` tinyint(4) NOT NULL DEFAULT '1',
  `product_information_status` tinyint(4) NOT NULL DEFAULT '1',
  `order_information_status` tinyint(4) NOT NULL DEFAULT '1',
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `email_templates`
--

INSERT INTO `email_templates` (`id`, `template_name`, `user_type`, `template_design_name`, `title`, `body`, `banner_image`, `image`, `logo`, `button_name`, `button_url`, `footer_text`, `copyright_text`, `pages`, `social_media`, `hide_field`, `button_content_status`, `product_information_status`, `order_information_status`, `status`, `created_at`, `updated_at`) VALUES
(1, 'forgot-password', 'customer', 'forgot-password', 'Change Password Request', '<p><b>Hi {userName},</b></p><p>Please click the link below to change your password.</p>', NULL, NULL, NULL, NULL, NULL, 'Please contact us for any queries,We are always happy to help.', 'Copyright2026 . All right reserved.', NULL, NULL, '[\"product_information\",\"order_information\",\"button_content\",\"banner_image\"]', 1, 1, 1, 1, '2026-11-25 03:18:32', '2026-11-25 03:18:32');

-- --------------------------------------------------------

--
-- Table structure for table `emergency_contacts`
--

CREATE TABLE `emergency_contacts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) NOT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `country_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(25) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` tinyint(1) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `erp_api_tokens`
--

CREATE TABLE `erp_api_tokens` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `api_key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `api_secret` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `webhook_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `last_used_at` timestamp NULL DEFAULT NULL,
  `webhook_last_dispatched_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `erp_webhook_deliveries`
--

CREATE TABLE `erp_webhook_deliveries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `erp_api_token_id` bigint(20) UNSIGNED NOT NULL,
  `event` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_id` bigint(20) UNSIGNED NOT NULL,
  `idempotency_key` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` smallint(5) UNSIGNED NOT NULL DEFAULT '0',
  `http_status` smallint(5) UNSIGNED DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `error_logs`
--

CREATE TABLE `error_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `status_code` int(11) NOT NULL,
  `url` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `hit_counts` int(11) NOT NULL DEFAULT '0',
  `redirect_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `redirect_status` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `error_logs`
--

INSERT INTO `error_logs` (`id`, `status_code`, `url`, `hit_counts`, `redirect_url`, `redirect_status`, `created_at`, `updated_at`) VALUES
(1, 404, 'http://127.0.0.1:8000/admin/messages/new-notification', 16, NULL, NULL, '2024-12-21 06:49:44', '2025-09-23 06:27:28'),
(2, 404, 'http://127.0.0.1:8000/admin/dashboard/real-time-activities', 4, NULL, NULL, '2025-02-13 08:40:56', '2025-09-23 06:27:28');

-- --------------------------------------------------------

--
-- Table structure for table `failed_jobs`
--

CREATE TABLE `failed_jobs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `connection` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `queue` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `flash_deals`
--

CREATE TABLE `flash_deals` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `featured` tinyint(1) NOT NULL DEFAULT '0',
  `background_color` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `text_color` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `banner` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `slug` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `product_id` int(11) DEFAULT NULL,
  `deal_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `flash_deal_products`
--

CREATE TABLE `flash_deal_products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `flash_deal_id` bigint(20) DEFAULT NULL,
  `product_id` bigint(20) DEFAULT NULL,
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `guest_users`
--

CREATE TABLE `guest_users` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `ip_address` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fcm_token` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `guest_users`
--

INSERT INTO `guest_users` (`id`, `ip_address`, `fcm_token`, `token_hash`, `created_at`, `updated_at`) VALUES
(1, '::1', NULL, NULL, '2026-06-16 10:16:49', '2026-06-16 10:16:49'),
(2, '127.0.0.1', NULL, NULL, '2026-11-25 03:19:08', '2026-11-25 03:19:08');

-- --------------------------------------------------------

--
-- Table structure for table `help_topics`
--

CREATE TABLE `help_topics` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'default',
  `question` text COLLATE utf8mb4_unicode_ci,
  `answer` text COLLATE utf8mb4_unicode_ci,
  `ranking` int(11) NOT NULL DEFAULT '1',
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `help_topics`
--

INSERT INTO `help_topics` (`id`, `type`, `question`, `answer`, `ranking`, `status`, `created_at`, `updated_at`) VALUES
(1, 'vendor_registration', 'How do I register as a seller?', 'To register, click on the \"Sign Up\" button, fill in your details, and verify your account via email.', 1, 1, NULL, NULL),
(2, 'vendor_registration', 'What are the fees for selling?', 'Our platform charges a small commission on each sale. There are no upfront listing fees.', 2, 1, NULL, NULL),
(3, 'vendor_registration', 'How do I upload products?', 'Log in to your seller account, go to the \"Upload Products\" section, and fill in the product details and images.', 3, 1, NULL, NULL),
(4, 'vendor_registration', 'How do I handle customer inquiries?', 'You can manage customer inquiries directly through our platform\'s messaging system, ensuring quick and efficient communication.', 4, 1, NULL, NULL),
(5, 'vendor_registration', 'How do I register as a seller?', 'To register, click on the \"Sign Up\" button, fill in your details, and verify your account via email.', 1, 1, NULL, NULL),
(6, 'vendor_registration', 'What are the fees for selling?', 'Our platform charges a small commission on each sale. There are no upfront listing fees.', 2, 1, NULL, NULL),
(7, 'vendor_registration', 'How do I upload products?', 'Log in to your seller account, go to the \"Upload Products\" section, and fill in the product details and images.', 3, 1, NULL, NULL),
(8, 'vendor_registration', 'How do I handle customer inquiries?', 'You can manage customer inquiries directly through our platform\'s messaging system, ensuring quick and efficient communication.', 4, 1, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `jobs`
--

CREATE TABLE `jobs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `queue` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` tinyint(3) UNSIGNED NOT NULL,
  `reserved_at` int(10) UNSIGNED DEFAULT NULL,
  `available_at` int(10) UNSIGNED NOT NULL,
  `created_at` int(10) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_accounts`
--

CREATE TABLE `ledger_accounts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `normal_side` varchar(6) COLLATE utf8mb4_unicode_ci NOT NULL,
  `parent_id` bigint(20) UNSIGNED DEFAULT NULL,
  `role` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `party_types` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_group` tinyint(1) NOT NULL DEFAULT '0',
  `is_system` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `currency` char(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `meta` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `ledger_accounts`
--

INSERT INTO `ledger_accounts` (`id`, `code`, `name`, `type`, `normal_side`, `parent_id`, `role`, `party_types`, `is_group`, `is_system`, `is_active`, `currency`, `description`, `meta`, `created_at`, `updated_at`) VALUES
(1, '1000', 'Cash on hand', 'asset', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(2, '1010', 'Payment gateway clearing', 'asset', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(3, '1020', 'Bank (payout account)', 'asset', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(4, '1100', 'Cash held by vendors', 'asset', 'debit', NULL, NULL, 'seller', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(5, '1110', 'Cash held by delivery men', 'asset', 'debit', NULL, NULL, 'delivery_man', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(6, '1120', 'COD held by couriers', 'asset', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(7, '1900', 'Payment suspense', 'asset', 'debit', NULL, NULL, 'customer', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(8, '2000', 'Customer wallet balances', 'liability', 'credit', NULL, NULL, 'customer', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(9, '2050', 'Customer order prepayments', 'liability', 'credit', NULL, NULL, 'customer', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(10, '2100', 'Payable to vendors', 'liability', 'credit', NULL, NULL, 'seller', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(11, '2101', 'Vendor payouts in process', 'liability', 'credit', NULL, NULL, 'seller', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(12, '2110', 'Payable to delivery men', 'liability', 'credit', NULL, NULL, 'delivery_man', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(13, '2111', 'Delivery-man payouts in process', 'liability', 'credit', NULL, NULL, 'delivery_man', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(14, '2120', 'Payable to auction owners', 'liability', 'credit', NULL, NULL, 'seller,customer', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(15, '2200', 'Tax payable', 'liability', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(16, '2500', 'Loyalty points liability', 'liability', 'credit', NULL, NULL, 'customer', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(17, '2600', 'Refunds payable', 'liability', 'credit', NULL, NULL, 'customer,seller', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(18, '3000', 'Opening balance equity', 'equity', 'credit', NULL, 'opening_balance_equity', NULL, 0, 1, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(19, '3100', 'Retained earnings', 'equity', 'credit', NULL, 'retained_earnings', NULL, 0, 1, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(20, '4000', 'Commission revenue', 'revenue', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(21, '4010', 'In-house sales', 'revenue', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(22, '4020', 'Shipping revenue', 'revenue', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(23, '4030', 'Subscription revenue', 'revenue', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(24, '4100', 'Auction commission revenue', 'revenue', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(25, '4110', 'Auction entry fee revenue', 'revenue', 'credit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(26, '5000', 'Platform-funded coupon discounts', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(27, '5010', 'Free delivery subsidy', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(28, '5020', 'New-customer referral discount', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(29, '5100', 'Wallet top-up bonus', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(30, '5110', 'Referral earnings', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(31, '5120', 'Loyalty point conversions', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(32, '5200', 'Delivery-man charges', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(33, '5210', 'Courier fees', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(42, '5900', 'Wallet adjustments and goodwill', 'expense', 'debit', NULL, NULL, NULL, 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(43, '5910', 'Rounding differences', 'expense', 'debit', NULL, 'rounding', NULL, 0, 1, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30'),
(44, '2510', 'Loyalty points not yet converted', 'asset', 'debit', NULL, NULL, 'customer', 0, 0, 1, NULL, NULL, NULL, '2026-11-25 03:18:30', '2026-11-25 03:18:30');

-- --------------------------------------------------------

--
-- Table structure for table `ledger_balances`
--

CREATE TABLE `ledger_balances` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `account_id` bigint(20) UNSIGNED NOT NULL,
  `party_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `party_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `debit_total` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `credit_total` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `last_entry_id` bigint(20) UNSIGNED DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_daily_summaries`
--

CREATE TABLE `ledger_daily_summaries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `summary_date` date NOT NULL,
  `business_module` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tag` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origin` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entry_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `debit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `credit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_entries`
--

CREATE TABLE `ledger_entries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `journal_id` bigint(20) UNSIGNED NOT NULL,
  `line_no` smallint(5) UNSIGNED NOT NULL,
  `account_id` bigint(20) UNSIGNED NOT NULL,
  `party_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `party_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `debit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `credit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tag` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `segment` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reference_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reference_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `memo` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dimensions` json DEFAULT NULL,
  `occurred_at` datetime NOT NULL,
  `period` char(7) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origin` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'live'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_journals`
--

CREATE TABLE `ledger_journals` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `number` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `event` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `idempotency_key` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `occurred_at` datetime NOT NULL,
  `period` char(7) COLLATE utf8mb4_unicode_ci NOT NULL,
  `segment` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL,
  `exchange_rate` decimal(30,12) NOT NULL DEFAULT '1.000000000000',
  `origin` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'live',
  `description` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_method` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_ref` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reversal_of_id` bigint(20) UNSIGNED DEFAULT NULL,
  `created_by_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_journal_figures`
--

CREATE TABLE `ledger_journal_figures` (
  `journal_id` bigint(20) UNSIGNED NOT NULL,
  `number` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `occurred_at` datetime NOT NULL,
  `segment` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `event` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origin` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL,
  `repeats_money` tinyint(1) NOT NULL DEFAULT '0',
  `has_revenue_line` tinyint(1) NOT NULL,
  `has_vendor_line` tinyint(1) NOT NULL,
  `amount` decimal(30,12) NOT NULL,
  `admin_amount` decimal(30,12) NOT NULL,
  `vendor_line_amount` decimal(30,12) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_outbox`
--

CREATE TABLE `ledger_outbox` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `observer` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `event` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `idempotency_key` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` json DEFAULT NULL,
  `revision` int(10) UNSIGNED NOT NULL DEFAULT '1',
  `attempts` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `last_error` text COLLATE utf8mb4_unicode_ci,
  `next_attempt_at` timestamp NULL DEFAULT NULL,
  `posted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_periods`
--

CREATE TABLE `ledger_periods` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `period` char(7) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `close_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `closing_journal_id` bigint(20) UNSIGNED DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_by_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `closed_by_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_reconciliation_issues`
--

CREATE TABLE `ledger_reconciliation_issues` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `reconciler` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `accounts` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `party_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `party_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `expected` decimal(30,12) NOT NULL,
  `actual` decimal(30,12) NOT NULL,
  `difference` decimal(30,12) NOT NULL,
  `meta` json DEFAULT NULL,
  `detected_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `resolution_note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_sequences`
--

CREATE TABLE `ledger_sequences` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `login_setups`
--

CREATE TABLE `login_setups` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `login_setups`
--

INSERT INTO `login_setups` (`id`, `key`, `value`, `created_at`, `updated_at`) VALUES
(1, 'login_options', '{\"manual_login\":1,\"otp_login\":0,\"social_login\":1}', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(2, 'social_media_for_login', '{\"google\":1,\"facebook\":1,\"apple\":1}', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(3, 'email_verification', '0', '2024-09-24 07:52:17', '2024-09-24 07:52:17'),
(4, 'phone_verification', '0', '2024-09-24 07:52:17', '2024-09-24 07:52:17');

-- --------------------------------------------------------

--
-- Table structure for table `loyalty_point_transactions`
--

CREATE TABLE `loyalty_point_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `transaction_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `credit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `debit` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `balance` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `reference` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `migrations`
--

CREATE TABLE `migrations` (
  `id` int(10) UNSIGNED NOT NULL,
  `migration` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `migrations`
--

INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES
(1, '2014_10_12_000000_create_users_table', 1),
(2, '2014_10_12_100000_create_password_resets_table', 1),
(3, '2019_08_19_000000_create_failed_jobs_table', 1),
(4, '2020_09_08_105159_create_admins_table', 1),
(5, '2020_09_08_111837_create_admin_roles_table', 1),
(6, '2020_09_16_142451_create_categories_table', 2),
(7, '2020_09_16_181753_create_categories_table', 3),
(8, '2020_09_17_134238_create_brands_table', 4),
(9, '2020_09_17_203054_create_attributes_table', 5),
(10, '2020_09_19_112509_create_coupons_table', 6),
(11, '2020_09_19_161802_create_curriencies_table', 7),
(12, '2020_09_20_114509_create_sellers_table', 8),
(13, '2020_09_23_113454_create_shops_table', 9),
(14, '2020_09_23_115615_create_shops_table', 10),
(15, '2020_09_23_153822_create_shops_table', 11),
(16, '2020_09_21_122817_create_products_table', 12),
(17, '2020_09_22_140800_create_colors_table', 12),
(18, '2020_09_28_175020_create_products_table', 13),
(19, '2020_09_28_180311_create_products_table', 14),
(20, '2020_10_04_105041_create_search_functions_table', 15),
(21, '2020_10_05_150730_create_customers_table', 15),
(22, '2020_10_08_133548_create_wishlists_table', 16),
(23, '2016_06_01_000001_create_oauth_auth_codes_table', 17),
(24, '2016_06_01_000002_create_oauth_access_tokens_table', 17),
(25, '2016_06_01_000003_create_oauth_refresh_tokens_table', 17),
(26, '2016_06_01_000004_create_oauth_clients_table', 17),
(27, '2016_06_01_000005_create_oauth_personal_access_clients_table', 17),
(28, '2020_10_06_133710_create_product_stocks_table', 17),
(29, '2020_10_06_134636_create_flash_deals_table', 17),
(30, '2020_10_06_134719_create_flash_deal_products_table', 17),
(31, '2020_10_08_115439_create_orders_table', 17),
(32, '2020_10_08_115453_create_order_details_table', 17),
(33, '2020_10_08_121135_create_shipping_addresses_table', 17),
(34, '2020_10_10_171722_create_business_settings_table', 17),
(35, '2020_09_19_161802_create_currencies_table', 18),
(36, '2020_10_12_152350_create_reviews_table', 18),
(37, '2020_10_12_161834_create_reviews_table', 19),
(38, '2020_10_12_180510_create_support_tickets_table', 20),
(39, '2020_10_14_140130_create_transactions_table', 21),
(40, '2020_10_14_143553_create_customer_wallets_table', 21),
(41, '2020_10_14_143607_create_customer_wallet_histories_table', 21),
(42, '2020_10_22_142212_create_support_ticket_convs_table', 21),
(43, '2020_10_24_234813_create_banners_table', 22),
(44, '2020_10_27_111557_create_shipping_methods_table', 23),
(45, '2020_10_27_114154_add_url_to_banners_table', 24),
(46, '2020_10_28_170308_add_shipping_id_to_order_details', 25),
(47, '2020_11_02_140528_add_discount_to_order_table', 26),
(48, '2020_11_03_162723_add_column_to_order_details', 27),
(49, '2020_11_08_202351_add_url_to_banners_table', 28),
(50, '2020_11_10_112713_create_help_topic', 29),
(51, '2020_11_10_141513_create_contacts_table', 29),
(52, '2020_11_15_180036_add_address_column_user_table', 30),
(53, '2020_11_18_170209_add_status_column_to_product_table', 31),
(54, '2020_11_19_115453_add_featured_status_product', 32),
(55, '2020_11_21_133302_create_deal_of_the_days_table', 33),
(56, '2020_11_20_172332_add_product_id_to_products', 34),
(57, '2020_11_27_234439_add__state_to_shipping_addresses', 34),
(58, '2020_11_28_091929_create_chattings_table', 35),
(59, '2020_12_02_011815_add_bank_info_to_sellers', 36),
(60, '2020_12_08_193234_create_social_medias_table', 37),
(61, '2020_12_13_122649_shop_id_to_chattings', 37),
(62, '2020_12_14_145116_create_seller_wallet_histories_table', 38),
(63, '2020_12_14_145127_create_seller_wallets_table', 38),
(64, '2020_12_15_174804_create_admin_wallets_table', 39),
(65, '2020_12_15_174821_create_admin_wallet_histories_table', 39),
(66, '2020_12_15_214312_create_feature_deals_table', 40),
(67, '2020_12_17_205712_create_withdraw_requests_table', 41),
(68, '2021_02_22_161510_create_notifications_table', 42),
(69, '2021_02_24_154706_add_deal_type_to_flash_deals', 43),
(70, '2021_03_03_204349_add_cm_firebase_token_to_users', 44),
(71, '2021_04_17_134848_add_column_to_order_details_stock', 45),
(72, '2021_05_12_155401_add_auth_token_seller', 46),
(73, '2021_06_03_104531_ex_rate_update', 47),
(74, '2021_06_03_222413_amount_withdraw_req', 48),
(75, '2021_06_04_154501_seller_wallet_withdraw_bal', 49),
(76, '2021_06_04_195853_product_dis_tax', 50),
(77, '2021_05_27_103505_create_product_translations_table', 51),
(78, '2021_06_17_054551_create_soft_credentials_table', 51),
(79, '2021_06_29_212549_add_active_col_user_table', 52),
(80, '2021_06_30_212619_add_col_to_contact', 53),
(81, '2021_07_01_160828_add_col_daily_needs_products', 54),
(82, '2021_07_04_182331_add_col_seller_sales_commission', 55),
(83, '2021_08_07_190655_add_seo_columns_to_products', 56),
(84, '2021_08_07_205913_add_col_to_category_table', 56),
(85, '2021_08_07_210808_add_col_to_shops_table', 56),
(86, '2021_08_14_205216_change_product_price_col_type', 56),
(87, '2021_08_16_201505_change_order_price_col', 56),
(88, '2021_08_16_201552_change_order_details_price_col', 56),
(89, '2019_09_29_154000_create_payment_cards_table', 57),
(90, '2021_08_17_213934_change_col_type_seller_earning_history', 57),
(91, '2021_08_17_214109_change_col_type_admin_earning_history', 57),
(92, '2021_08_17_214232_change_col_type_admin_wallet', 57),
(93, '2021_08_17_214405_change_col_type_seller_wallet', 57),
(94, '2021_08_22_184834_add_publish_to_products_table', 57),
(95, '2021_09_08_211832_add_social_column_to_users_table', 57),
(96, '2021_09_13_165535_add_col_to_user', 57),
(97, '2021_09_19_061647_add_limit_to_coupons_table', 57),
(98, '2021_09_20_020716_add_coupon_code_to_orders_table', 57),
(99, '2021_09_23_003059_add_gst_to_sellers_table', 57),
(100, '2021_09_28_025411_create_order_transactions_table', 57),
(101, '2021_10_02_185124_create_carts_table', 57),
(102, '2021_10_02_190207_create_cart_shippings_table', 57),
(103, '2021_10_03_194334_add_col_order_table', 57),
(104, '2021_10_03_200536_add_shipping_cost', 57),
(105, '2021_10_04_153201_add_col_to_order_table', 57),
(106, '2021_10_07_172701_add_col_cart_shop_info', 57),
(107, '2021_10_07_184442_create_phone_or_email_verifications_table', 57),
(108, '2021_10_07_185416_add_user_table_email_verified', 57),
(109, '2021_10_11_192739_add_transaction_amount_table', 57),
(110, '2021_10_11_200850_add_order_verification_code', 57),
(111, '2021_10_12_083241_add_col_to_order_transaction', 57),
(112, '2021_10_12_084440_add_seller_id_to_order', 57),
(113, '2021_10_12_102853_change_col_type', 57),
(114, '2021_10_12_110434_add_col_to_admin_wallet', 57),
(115, '2021_10_12_110829_add_col_to_seller_wallet', 57),
(116, '2021_10_13_091801_add_col_to_admin_wallets', 57),
(117, '2021_10_13_092000_add_col_to_seller_wallets_tax', 57),
(118, '2021_10_13_165947_rename_and_remove_col_seller_wallet', 57),
(119, '2021_10_13_170258_rename_and_remove_col_admin_wallet', 57),
(120, '2021_10_14_061603_column_update_order_transaction', 57),
(121, '2021_10_15_103339_remove_col_from_seller_wallet', 57),
(122, '2021_10_15_104419_add_id_col_order_tran', 57),
(123, '2021_10_15_213454_update_string_limit', 57),
(124, '2021_10_16_234037_change_col_type_translation', 57),
(125, '2021_10_16_234329_change_col_type_translation_1', 57),
(126, '2021_10_27_091250_add_shipping_address_in_order', 58),
(127, '2021_01_24_205114_create_paytabs_invoices_table', 59),
(128, '2021_11_20_043814_change_pass_reset_email_col', 59),
(129, '2021_11_25_043109_create_delivery_men_table', 60),
(130, '2021_11_25_062242_add_auth_token_delivery_man', 60),
(131, '2021_11_27_043405_add_deliveryman_in_order_table', 60),
(132, '2021_11_27_051432_create_delivery_histories_table', 60),
(133, '2021_11_27_051512_add_fcm_col_for_delivery_man', 60),
(134, '2021_12_15_123216_add_columns_to_banner', 60),
(135, '2022_01_04_100543_add_order_note_to_orders_table', 60),
(136, '2022_01_10_034952_add_lat_long_to_shipping_addresses_table', 60),
(137, '2022_01_10_045517_create_billing_addresses_table', 60),
(138, '2022_01_11_040755_add_is_billing_to_shipping_addresses_table', 60),
(139, '2022_01_11_053404_add_billing_to_orders_table', 60),
(140, '2022_01_11_234310_add_firebase_toke_to_sellers_table', 60),
(141, '2022_01_16_121801_change_colu_type', 60),
(142, '2022_01_22_101601_change_cart_col_type', 61),
(143, '2022_01_23_031359_add_column_to_orders_table', 61),
(144, '2022_01_28_235054_add_status_to_admins_table', 61),
(145, '2022_02_01_214654_add_pos_status_to_sellers_table', 61),
(146, '2019_12_14_000001_create_personal_access_tokens_table', 62),
(147, '2022_02_11_225355_add_checked_to_orders_table', 62),
(148, '2022_02_14_114359_create_refund_requests_table', 62),
(149, '2022_02_14_115757_add_refund_request_to_order_details_table', 62),
(150, '2022_02_15_092604_add_order_details_id_to_transactions_table', 62),
(151, '2022_02_15_121410_create_refund_transactions_table', 62),
(152, '2022_02_24_091236_add_multiple_column_to_refund_requests_table', 62),
(153, '2022_02_24_103827_create_refund_statuses_table', 62),
(154, '2022_03_01_121420_add_refund_id_to_refund_transactions_table', 62),
(155, '2022_03_10_091943_add_priority_to_categories_table', 63),
(156, '2022_03_13_111914_create_shipping_types_table', 63),
(157, '2022_03_13_121514_create_category_shipping_costs_table', 63),
(158, '2022_03_14_074413_add_four_column_to_products_table', 63),
(159, '2022_03_15_105838_add_shipping_to_carts_table', 63),
(160, '2022_03_16_070327_add_shipping_type_to_orders_table', 63),
(161, '2022_03_17_070200_add_delivery_info_to_orders_table', 63),
(162, '2022_03_18_143339_add_shipping_type_to_carts_table', 63),
(163, '2022_04_06_020313_create_subscriptions_table', 64),
(164, '2022_04_12_233704_change_column_to_products_table', 64),
(165, '2022_04_19_095926_create_jobs_table', 64),
(166, '2022_05_12_104247_create_wallet_transactions_table', 65),
(167, '2022_05_12_104511_add_two_column_to_users_table', 65),
(168, '2022_05_14_063309_create_loyalty_point_transactions_table', 65),
(169, '2022_05_26_044016_add_user_type_to_password_resets_table', 65),
(170, '2022_04_15_235820_add_provider', 66),
(171, '2022_07_21_101659_add_code_to_products_table', 66),
(172, '2022_07_26_103744_add_notification_count_to_notifications_table', 66),
(173, '2022_07_31_031541_add_minimum_order_qty_to_products_table', 66),
(174, '2022_08_11_172839_add_product_type_and_digital_product_type_and_digital_file_ready_to_products', 67),
(175, '2022_08_11_173941_add_product_type_and_digital_product_type_and_digital_file_to_order_details', 67),
(176, '2022_08_20_094225_add_product_type_and_digital_product_type_and_digital_file_ready_to_carts_table', 67),
(177, '2022_10_04_160234_add_banking_columns_to_delivery_men_table', 68),
(178, '2022_10_04_161339_create_deliveryman_wallets_table', 68),
(179, '2022_10_04_184506_add_deliverymanid_column_to_withdraw_requests_table', 68),
(180, '2022_10_11_103011_add_deliverymans_columns_to_chattings_table', 68),
(181, '2022_10_11_144902_add_deliverman_id_cloumn_to_reviews_table', 68),
(182, '2022_10_17_114744_create_order_status_histories_table', 68),
(183, '2022_10_17_120840_create_order_expected_delivery_histories_table', 68),
(184, '2022_10_18_084245_add_deliveryman_charge_and_expected_delivery_date', 68),
(185, '2022_10_18_130938_create_delivery_zip_codes_table', 68),
(186, '2022_10_18_130956_create_delivery_country_codes_table', 68),
(187, '2022_10_20_164712_create_delivery_man_transactions_table', 68),
(188, '2022_10_27_145604_create_emergency_contacts_table', 68),
(189, '2022_10_29_182930_add_is_pause_cause_to_orders_table', 68),
(190, '2022_10_31_150604_add_address_phone_country_code_column_to_delivery_men_table', 68),
(191, '2022_11_05_185726_add_order_id_to_reviews_table', 68),
(192, '2022_11_07_190749_create_deliveryman_notifications_table', 68),
(193, '2022_11_08_132745_change_transaction_note_type_to_withdraw_requests_table', 68),
(194, '2022_11_10_193747_chenge_order_amount_seller_amount_admin_commission_delivery_charge_tax_toorder_transactions_table', 68),
(195, '2022_12_17_035723_few_field_add_to_coupons_table', 69),
(196, '2022_12_26_231606_add_coupon_discount_bearer_and_admin_commission_to_orders', 69),
(197, '2023_01_04_003034_alter_billing_addresses_change_zip', 69),
(198, '2023_01_05_121600_change_id_to_transactions_table', 69),
(199, '2023_02_02_113330_create_product_tag_table', 70),
(200, '2023_02_02_114518_create_tags_table', 70),
(201, '2023_02_02_152248_add_tax_model_to_products_table', 70),
(202, '2023_02_02_152718_add_tax_model_to_order_details_table', 70),
(203, '2023_02_02_171034_add_tax_type_to_carts', 70),
(204, '2023_02_06_124447_add_color_image_column_to_products_table', 70),
(205, '2023_02_07_120136_create_withdrawal_methods_table', 70),
(206, '2023_02_07_175939_add_withdrawal_method_id_and_withdrawal_method_fields_to_withdraw_requests_table', 70),
(207, '2023_02_08_143314_add_vacation_start_and_vacation_end_and_vacation_not_column_to_shops_table', 70),
(208, '2023_02_09_104656_add_payment_by_and_payment_not_to_orders_table', 70),
(209, '2023_03_27_150723_add_expires_at_to_phone_or_email_verifications', 71),
(210, '2023_04_17_095721_create_shop_followers_table', 71),
(211, '2023_04_17_111249_add_bottom_banner_to_shops_table', 71),
(212, '2023_04_20_125423_create_product_compares_table', 71),
(213, '2023_04_30_165642_add_category_sub_category_and_sub_sub_category_add_in_product_table', 71),
(214, '2023_05_16_131006_add_expires_at_to_password_resets', 71),
(215, '2023_05_17_044243_add_visit_count_to_tags_table', 71),
(216, '2023_05_18_000403_add_title_and_subtitle_and_background_color_and_button_text_to_banners_table', 71),
(217, '2023_05_21_111300_add_login_hit_count_and_is_temp_blocked_and_temp_block_time_to_users_table', 71),
(218, '2023_05_21_111600_add_login_hit_count_and_is_temp_blocked_and_temp_block_time_to_phone_or_email_verifications_table', 71),
(219, '2023_05_21_112215_add_login_hit_count_and_is_temp_blocked_and_temp_block_time_to_password_resets_table', 71),
(220, '2023_06_04_210726_attachment_lenght_change_to_reviews_table', 71),
(221, '2023_06_05_115153_add_referral_code_and_referred_by_to_users_table', 72),
(222, '2023_06_21_002658_add_offer_banner_to_shops_table', 72),
(223, '2023_07_08_210747_create_most_demandeds_table', 72),
(224, '2023_07_31_111419_add_minimum_order_amount_to_sellers_table', 72),
(225, '2023_08_03_105256_create_offline_payment_methods_table', 72),
(226, '2023_08_07_131013_add_is_guest_column_to_carts_table', 72),
(227, '2023_08_07_170601_create_offline_payments_table', 72),
(228, '2023_08_12_102355_create_add_fund_bonus_categories_table', 72),
(229, '2023_08_12_215346_create_guest_users_table', 72),
(230, '2023_08_12_215659_add_is_guest_column_to_orders_table', 72),
(231, '2023_08_12_215933_add_is_guest_column_to_shipping_addresses_table', 72),
(232, '2023_08_15_000957_add_email_column_toshipping_address_table', 72),
(233, '2023_08_17_222330_add_identify_related_columns_to_admins_table', 72),
(234, '2023_08_20_230624_add_sent_by_and_send_to_in_notifications_table', 72),
(235, '2023_08_20_230911_create_notification_seens_table', 72),
(236, '2023_08_21_042331_add_theme_to_banners_table', 72),
(237, '2023_08_24_150009_add_free_delivery_over_amount_and_status_to_seller_table', 72),
(238, '2023_08_26_161214_add_is_shipping_free_to_orders_table', 72),
(239, '2023_08_26_173523_add_payment_method_column_to_wallet_transactions_table', 72),
(240, '2023_08_26_204653_add_verification_status_column_to_orders_table', 72),
(241, '2023_08_26_225113_create_order_delivery_verifications_table', 72),
(242, '2023_09_03_212200_add_free_delivery_responsibility_column_to_orders_table', 72),
(243, '2023_09_23_153314_add_shipping_responsibility_column_to_orders_table', 72),
(244, '2023_09_25_152733_create_digital_product_otp_verifications_table', 72),
(245, '2023_09_27_191638_add_attachment_column_to_support_ticket_convs_table', 73),
(246, '2023_10_01_205117_add_attachment_column_to_chattings_table', 73),
(247, '2023_10_07_182714_create_notification_messages_table', 73),
(248, '2023_10_21_113354_add_app_language_column_to_users_table', 73),
(249, '2023_10_21_123433_add_app_language_column_to_sellers_table', 73),
(250, '2023_10_21_124657_add_app_language_column_to_delivery_men_table', 73),
(251, '2023_10_22_130225_add_attachment_to_support_tickets_table', 73),
(252, '2023_10_25_113233_make_message_nullable_in_chattings_table', 73),
(253, '2023_10_30_152005_make_attachment_column_type_change_to_reviews_table', 73),
(254, '2024_01_14_192546_add_slug_to_shops_table', 74),
(255, '2024_01_25_175421_add_country_code_to_emergency_contacts_table', 75),
(256, '2024_02_01_200417_add_denied_count_and_approved_count_to_refund_requests_table', 75),
(257, '2024_03_11_130425_add_seen_notification_and_notification_receiver_to_chattings_table', 76),
(258, '2024_03_12_123322_update_images_column_in_refund_requests_table', 76),
(259, '2024_03_21_134659_change_denied_note_column_type_to_text', 76),
(260, '2024_04_03_093637_create_email_templates_table', 77),
(261, '2024_04_17_102137_add_is_checked_column_to_carts_table', 77),
(262, '2024_04_23_130436_create_vendor_registration_reasons_table', 77),
(263, '2024_04_24_093932_add_type_to_help_topics_table', 77),
(264, '2024_05_20_133216_create_review_replies_table', 78),
(265, '2024_05_20_163043_add_image_alt_text_to_brands_table', 78),
(266, '2024_05_26_152030_create_digital_product_variations_table', 78),
(267, '2024_05_26_152339_create_product_seos_table', 78),
(268, '2024_05_27_184401_add_digital_product_file_types_and_digital_product_extensions_to_products_table', 78),
(269, '2024_05_30_101603_create_storages_table', 78),
(270, '2024_06_10_174952_create_robots_meta_contents_table', 78),
(271, '2024_06_12_105137_create_error_logs_table', 78),
(272, '2024_07_03_130217_add_storage_type_columns_to_product_table', 78),
(273, '2024_07_03_153301_add_icon_storage_type_to_catogory_table', 78),
(274, '2024_07_03_171214_add_image_storage_type_to_brands_table', 78),
(275, '2024_07_03_185048_add_storage_type_columns_to_shop_table', 78),
(276, '2024_07_31_133306_create_login_setups_table', 79),
(277, '2024_08_04_123750_add_preview_file_to_products_table', 79),
(278, '2024_08_04_123805_create_authors_table', 79),
(279, '2024_08_04_123845_create_publishing_houses_table', 79),
(280, '2024_08_04_124023_create_digital_product_authors_table', 79),
(281, '2024_08_04_124046_create_digital_product_publishing_houses_table', 79),
(282, '2024_08_25_130313_modify_email_column_as_nullable_in_users_table', 79),
(283, '2024_08_26_130313_modify_token_column_as_text_in_phone_or_email_verifications_table', 79),
(284, '2024_10_01_130036_add_paid_amount_column_in_orders_table', 80),
(285, '2024_10_01_131352_create_restock_products_table', 80),
(286, '2024_10_01_132315_create_restock_product_customers_table', 80),
(287, '2024_11_02_075917_create_stock_clearance_setups_table', 81),
(288, '2024_11_02_075931_create_stock_clearance_products_table', 81),
(289, '2024_11_04_162929_create_analytic_scripts_table', 81),
(290, '2024_12_26_210457_create_blogs_table', 82),
(291, '2024_12_26_210615_create_blog_categories_table', 82),
(292, '2024_12_31_170955_bring_change_amount_column_in_orders_table', 82),
(293, '2025_01_02_180849_create_blog_translations_table', 82),
(294, '2025_01_12_104824_create_blog_seos_table', 82),
(295, '2025_02_10_165648_change_paid_amount_column_typein_orders_table', 82),
(296, '2025_03_08_201607_create_business_pages_table', 83),
(297, '2025_03_08_204555_create_attachments_table', 83),
(298, '2025_04_16_154104_modify_loyalty_point_column_in_users_table', 83),
(299, '2025_05_19_125200_add_setup_guide_column_in_shops_table', 84),
(300, '2025_05_25_143452_modify_vacation_column_in_shops_table', 84),
(301, '2025_05_26_205629_create_recent_searches_table', 84),
(302, '2025_05_27_202411_create_vendor_withdraw_method_infos_table', 84),
(303, '2025_06_03_171327_create_referral_customers_table', 84),
(304, '2025_06_11_171704_add_refer_and_earn_discount_to_orders_table', 84),
(305, '2025_06_12_202801_add_tin_fields_to_shops_table', 84),
(306, '2025_06_26_233404_add_stock_limit_to_sellers_table', 84),
(307, '2025_07_02_181417_modify_coupon_amount_column_in_coupons_table', 84),
(308, '2025_07_13_021823_modify_wallet_balance_column_in_users_table', 84),
(309, '2025_07_20_162709_modify_details_column_in_products_table', 85),
(310, '2025_07_20_162748_modify_value_column_in_translations_table', 85),
(311, '2025_07_24_104352_create_order_details_rewards_table', 85),
(312, '2025_07_24_223430_add_deliveryman_assigned_at_column_in_orders_table', 85),
(313, '2025_07_24_225116_add_refund_started_at_column_in_order_details_table', 85),
(314, '2025_08_04_103017_add_author_type_to_shops_table', 85),
(315, '2025_08_06_230845_modify_some_string_column_in_products_table', 85),
(316, '2025_08_11_213029_modify_product_details_column_in_order_details_table', 85),
(317, '2025_05_26_115043_create_system_tax_setups_table', 86),
(318, '2025_05_26_115643_create_taxes_table', 86),
(319, '2025_05_26_120030_create_tax_additional_setups_table', 86),
(320, '2025_05_26_120912_create_taxables_table', 86),
(321, '2025_05_26_121656_create_order_taxes_table', 86),
(322, '2025_08_23_235027_modify_tax_related_column_in_products_table', 86),
(323, '2025_08_26_183607_modify_tax_related_column_in_carts_table', 86),
(324, '2025_08_27_213749_add_total_tax_amount_column_to_orders_table', 86),
(325, '2025_08_31_222732_modify_amount_related_column_in_carts_table', 86),
(326, '2025_09_03_105451_modify_cost_column_in_shipping_methods_table', 86),
(327, '2025_09_03_105619_modify_shipping_cost_column_in_cart_shippings_table', 86),
(328, '2025_09_03_172258_create_ai_settings_table', 86),
(329, '2025_09_03_202802_create_ai_setting_logs_table', 86),
(330, '2025_09_04_174517_add_shop_id_to_order_transactions_table', 86),
(331, '2025_09_08_174517_add_shop_id_to_products_table', 86),
(332, '2025_09_15_180617_modify_colors_column_in_products_table', 86),
(333, '2025_11_04_201638_change_double_to_decimal_in_orders_table', 87),
(334, '2025_11_06_170735_add_slug_to_brands_table', 87),
(335, '2025_11_06_185319_create_seo_meta_table', 87),
(336, '2026_01_11_211839_create_order_edit_histories_table', 88),
(337, '2026_01_13_165849_add_edited_status_to_orders_table', 88),
(338, '2026_01_20_152719_add_edit_amounts_to_orders_table', 88),
(339, '2026_01_22_151155_update_add_fund_bonus_categories_table', 88),
(340, '2026_01_22_153232_update_admin_wallets_amount_columns', 88),
(341, '2026_01_22_153441_update_category_shipping_costs_table', 88),
(342, '2026_01_22_153551_update_customer_wallets_amount_columns', 88),
(343, '2026_01_22_153805_update_customer_wallet_histories_amount_column', 88),
(344, '2026_01_22_154413_update_deal_of_the_days_discount_column', 88),
(345, '2026_01_22_154515_update_deliveryman_wallets_amount_columns', 88),
(346, '2026_01_22_155945_update_delivery_man_transactions_amount_columns', 88),
(347, '2026_01_22_160344_update_flash_deal_products_discount_column', 88),
(348, '2026_01_22_163451_update_loyalty_point_transactions_amount_columns', 88),
(349, '2026_01_22_163620_update_order_details_amount_columns', 88),
(350, '2026_01_22_163845_update_order_transactions_amount_columns', 88),
(351, '2026_01_22_164020_update_payment_requests_amount_column', 88),
(352, '2026_01_22_164104_update_paytabs_invoices_amount_column', 88),
(353, '2026_01_22_164214_update_products_price_columns', 88),
(354, '2026_01_22_164309_update_product_stocks_price_column', 88),
(355, '2026_01_22_164433_update_referral_customers_amount_columns', 88),
(356, '2026_01_22_164519_update_refund_requests_amount_column', 88),
(357, '2026_01_22_164609_update_refund_transactions_amount_column', 88),
(358, '2026_01_22_164738_update_sellers_money_columns', 88),
(359, '2026_01_22_164826_update_seller_wallets_money_columns', 88),
(360, '2026_01_22_164958_update_seller_wallet_histories_amount_column', 88),
(361, '2026_01_22_165234_update_transactions_amount_column', 88),
(362, '2026_01_22_165803_update_wallet_transactions_decimal_precision', 88),
(363, '2026_02_25_163505_add_indexes_to_orders_table', 89),
(364, '2026_02_25_163601_add_indexes_to_products_table', 89),
(365, '2026_02_25_163645_add_indexes_to_order_details_table', 89),
(366, '2026_02_25_163731_add_indexes_to_shops_table', 89),
(367, '2026_02_26_172145_add_full_phone_to_delivery_men_table', 89),
(368, '2026_03_10_112011_add_method_type_with_comment_to_withdraw_requests_table', 89),
(369, '2026_04_13_180435_update_deliveryman_wallets_precision', 90),
(370, '2026_04_22_140000_create_v2_sidebar_pins_table', 90),
(371, '2026_04_23_120000_rename_admin_role_module_access_keys', 90),
(372, '2026_05_07_000001_update_all_decimal_columns_to_40_20', 91),
(373, '2026_03_29_140000_add_unique_index_to_seo_meta_info_table', 92),
(374, '2026_04_04_000001_add_customer_generate_limit_to_ai_settings_table', 92),
(375, '2026_04_04_120000_add_auction_home_status_to_categories_table', 92),
(376, '2026_04_16_100020_add_added_by_index_to_products_table', 92),
(377, '2026_04_28_000001_add_vendor_customer_status_to_withdrawal_methods_table', 92),
(378, '2026_05_05_000001_add_active_scope_indexes_to_products_sellers_brands_table', 92),
(379, '2026_05_07_152641_add_cm_firebase_token_web_to_users_table', 92),
(380, '2026_05_10_000001_add_cm_firebase_token_web_to_sellers_table', 92),
(381, '2026_05_17_120000_add_tax_for_column_to_tax_tables', 92),
(382, '2026_06_08_000001_add_customer_image_upload_limit_to_ai_settings_table', 92),
(410, '2026_06_18_000001_create_ai_chat_sessions_table', 93),
(411, '2026_06_18_000002_create_ai_chat_messages_table', 93),
(412, '2026_06_25_000001_create_product_views_table', 93),
(413, '2026_06_25_000002_create_customer_searches_table', 93),
(414, '2026_06_25_000003_add_recommendation_activity_indexes', 93),
(415, '2026_06_28_000001_create_erp_api_tokens_table', 93),
(416, '2026_07_01_120000_modify_token_column_as_text_in_password_resets_table', 93),
(417, '2026_03_25_172950_create_auction_products_table', 94),
(418, '2026_03_29_051417_create_auction_participants_table', 94),
(419, '2026_03_29_051418_create_auction_bids_table', 94),
(420, '2026_03_29_051419_create_auction_bid_logs_table', 94),
(421, '2026_03_29_051420_create_auction_transactions_table', 94),
(422, '2026_03_29_051421_create_auction_notifications_table', 94),
(423, '2026_03_29_051422_create_auction_entry_fees_table', 94),
(424, '2026_03_29_051424_create_auction_withdraws_table', 94),
(425, '2026_03_29_051425_create_auction_recent_views_table', 94),
(426, '2026_04_07_100000_create_auction_edit_histories_table', 94),
(427, '2026_04_07_100001_create_auction_saved_products_table', 94),
(428, '2026_04_18_000000_create_builder_setups_table', 94),
(429, '2026_04_26_000000_create_auction_commission_payments_table', 94),
(430, '2026_04_30_165924_add_tenant_columns_to_builder_setups_table', 94),
(431, '2026_05_03_103501_create_tenant_domain_configs_table', 94),
(432, '2026_06_07_150719_add_previous_user_id_and_meta_to_auction_edit_histories', 94),
(433, '2026_06_07_160000_backfill_transaction_id_on_auction_transactions', 94),
(434, '2026_06_11_120000_create_auction_tags_table', 94),
(435, '2026_06_11_120001_create_auction_product_tag_table', 94),
(436, '2026_06_13_120000_rename_auction_translation_details_key_to_description', 94),
(437, '2026_07_09_000000_add_context_to_shipping_tables', 94),
(438, '2026_07_13_000000_add_business_module_to_notification_messages_table', 94),
(439, '2026_07_13_000000_update_sellers_table', 94),
(440, '2026_07_13_100000_add_business_module_to_banners_table', 94),
(441, '2026_07_13_110000_update_coupons_table', 94),
(442, '2026_07_13_120000_add_business_module_to_categories_table', 94),
(443, '2026_07_14_000000_create_campaigns_table', 94),
(444, '2026_07_14_100000_create_campaign_shops_table', 94),
(445, '2026_07_14_100100_create_campaign_shop_products_table', 94),
(446, '2026_07_19_100001_create_courier_provider_settings_table', 94),
(447, '2026_07_19_100002_create_courier_shipments_table', 94),
(448, '2026_07_19_100003_create_courier_tracking_events_table', 94),
(449, '2026_07_19_100004_create_courier_webhook_logs_table', 94),
(450, '2026_07_26_120000_add_missing_indexes_from_query_audit', 94),
(451, '2026_07_27_100005_create_courier_provider_addresses_table', 94),
(452, '2026_07_29_100006_add_owner_to_courier_provider_settings_table', 94),
(453, '2026_07_29_100007_add_owner_to_courier_shipments_table', 94),
(454, '2026_07_29_100008_add_owner_to_courier_provider_addresses_table', 94),
(455, '2026_08_06_120000_add_auth_token_phone_translation_indexes', 94),
(456, '2026_08_08_000000_update_products_table', 94),
(457, '2026_08_08_100009_add_supersede_and_dispatch_details_to_courier_shipments_table', 94),
(458, '2026_08_10_100010_scope_courier_shipment_consignment_uniqueness', 94),
(459, '2026_08_10_100100_update_courier_tables', 94),
(460, '2026_08_23_094754_update_brands_table', 94),
(461, '2026_08_23_120610_add_business_module_to_attributes_table', 94),
(462, '2026_08_27_120000_update_shops_table', 94),
(463, '2026_08_30_100000_add_business_module_to_notifications_table', 94),
(464, '2026_08_30_100020_create_products_retail_table', 94),
(465, '2026_08_30_110000_create_products_wholesale_table', 94),
(466, '2026_08_30_110010_create_products_wholesale_attribute_images_table', 94),
(467, '2026_08_30_110020_create_product_faqs_table', 94),
(468, '2026_08_31_100000_add_business_module_and_campaign_id_to_carts_table', 94),
(469, '2026_08_31_100010_add_business_module_to_orders_table', 94),
(470, '2026_08_31_100020_add_campaign_id_to_order_details_table', 94),
(471, '2026_08_31_120000_add_type_index_to_business_settings_table', 94),
(472, '2026_09_01_000000_add_v6_auth_lookup_indexes', 94),
(473, '2026_09_01_120000_add_support_ticket_and_chat_lookup_indexes', 94),
(474, '2026_09_01_140000_update_shipping_addresses_table', 94),
(475, '2026_09_02_120000_add_deliveryman_wallet_lookup_indexes', 94),
(476, '2026_09_02_140000_add_deliveryman_chat_and_review_indexes', 94),
(477, '2026_09_07_000000_add_business_module_column_to_system_tax_setups_table', 94),
(478, '2026_09_07_000001_add_business_module_column_to_taxes_table', 94),
(479, '2026_09_08_120000_create_shop_tin_documents_table', 94),
(480, '2026_09_10_100000_add_owner_indexes_to_taxables_table', 94),
(481, '2026_09_10_100005_provision_business_module_tax_setups', 94),
(482, '2026_09_10_110000_clone_retail_master_data_for_auction', 94),
(483, '2026_09_12_090000_add_auction_performance_indexes', 94),
(484, '2026_09_12_100000_update_auction_products_table', 94),
(485, '2026_09_14_090000_add_dashboard_aggregate_indexes', 94),
(486, '2026_09_14_100000_rename_auction_recent_views_to_product_recent_views', 94),
(487, '2026_09_15_090000_create_auction_report_exports_table', 94),
(488, '2026_09_16_090000_add_auction_commission_percentage_to_sellers_table', 94),
(489, '2026_09_17_100011_add_business_module_to_courier_provider_settings_table', 94),
(490, '2026_09_17_100012_add_business_module_to_courier_provider_addresses_table', 94),
(491, '2026_09_17_100013_add_business_module_to_courier_shipments_table', 94),
(492, '2026_09_19_100000_add_business_module_to_support_tickets_table', 94),
(493, '2026_09_19_100010_add_business_module_to_chattings_table', 94),
(494, '2026_09_20_100000_add_business_module_to_loyalty_point_transactions_table', 94),
(495, '2026_09_21_000001_add_business_module_to_ai_chat_sessions_table', 94),
(496, '2026_09_22_115900_update_admin_roles_table', 94),
(497, '2026_09_27_090000_retag_auction_wallet_transaction_types', 94),
(498, '2026_09_27_100010_seed_wholesale_customer_push_notification_messages', 94),
(499, '2026_09_27_100014_backfill_order_delivery_type_from_courier_shipments', 94),
(500, '2026_09_27_100020_seed_wholesale_seller_push_notification_messages', 94),
(501, '2026_09_27_100030_seed_wholesale_delivery_man_push_notification_messages', 94),
(502, '2026_09_27_131730_add_business_module_to_recent_searches_table', 94),
(503, '2026_09_28_181012_change_support_ticket_message_columns_to_text', 94),
(504, '2026_09_28_182050_add_business_module_to_wallet_transactions_table', 94),
(505, '2026_09_29_090000_link_entry_fee_transactions_to_participants', 94),
(506, '2026_10_01_120000_create_shop_recent_views_table', 94),
(507, '2026_10_03_120000_keep_latest_twenty_wholesale_recent_views', 94),
(508, '2026_10_04_125057_add_verified_notice_seen_at_to_sellers_table', 94),
(509, '2026_10_12_151834_move_shared_push_notification_messages_to_common_module', 94),
(510, '2026_10_15_120000_record_installed_addon_versions', 94),
(511, '2026_10_17_100000_repair_table_engines_charsets_and_primary_keys', 94),
(512, '2026_10_17_100100_create_ledger_tables', 94),
(513, '2026_10_17_100200_convert_money_and_key_column_types', 94),
(514, '2026_10_19_000000_convert_language_codes_and_secure_settings', 94),
(515, '2026_10_19_110100_add_lookup_indexes_and_unique_keys', 94),
(516, '2026_10_19_121200_rebuild_storages_owner_key', 94),
(517, '2026_10_19_131500_convert_order_taxes_money_and_keys', 94),
(518, '2026_10_19_131800_convert_auction_notification_and_transaction_ids', 94),
(519, '2026_10_19_141900_add_product_satellite_foreign_keys', 94),
(520, '2026_10_19_141900_add_wholesale_satellite_foreign_keys', 94),
(521, '2026_10_19_142000_add_category_shipping_cost_unique', 94),
(522, '2026_10_19_142100_index_blog_slugs_and_keys', 94),
(523, '2026_10_19_152510_add_product_read_models_and_report_indexes', 94),
(524, '2026_10_19_152600_drop_redundant_ai_chat_indexes', 94),
(525, '2026_10_19_152600_drop_redundant_builder_index', 94),
(526, '2026_10_19_152610_update_auction_indexes', 94),
(527, '2026_10_19_180000_repair_empty_blog_category_slugs', 94),
(528, '2026_10_19_190100_add_price_drop_columns_and_refresh_discounts', 94),
(529, '2026_10_21_100100_convert_money_history_to_ledger', 94),
(530, '2026_10_21_100200_add_promotion_and_payment_request_columns', 94),
(531, '2026_10_21_100300_finish_ledger_upgrade', 94),
(532, '2026_10_25_085000_add_auction_wallets_and_product_columns', 94),
(533, '2026_10_25_095000_create_platform_support_tables', 94),
(534, '2026_10_25_130100_move_auction_report_exports_to_report_exports', 94),
(535, '2026_10_27_095000_upgrade_passport_and_harden_auth_tokens', 94),
(536, '2026_11_06_120000_create_report_summary_tables', 94),
(537, '2026_11_12_200000_rebuild_daily_report_summaries', 94),
(538, '2026_11_15_120000_add_wholesale_stock_limit_to_sellers_table', 94),
(539, '2026_11_15_131310_set_delivery_man_new_order_assigned_message_default', 94),
(540, '2026_11_16_120000_create_advanced_search_records_table', 94),
(541, '2026_11_16_120100_add_owner_uri_unique_key_to_recent_searches_table', 94),
(542, '2026_11_16_120806_add_platform_coupon_share_to_refund_requests_table', 94),
(543, '2026_11_17_101222_add_commission_due_to_seller_wallets_table', 94),
(544, '2026_11_17_121953_add_owner_figures_index_to_product_category_facet_counts_table', 94),
(545, '2026_11_17_131017_create_vendor_commission_due_payments_table', 94),
(546, '2026_11_17_131904_add_delivered_product_orders_index_to_order_details_table', 94),
(547, '2026_11_17_151503_add_journal_amount_index_to_ledger_entries_table', 94),
(548, '2026_11_17_151504_widen_order_refund_product_index_on_order_details_table', 94),
(549, '2026_11_17_162311_add_account_amount_index_to_ledger_entries_table', 94),
(550, '2026_11_17_163331_widen_portfolio_index_on_products_table', 94),
(551, '2026_11_17_163850_add_customer_forgot_password_method_setting', 94),
(552, '2026_11_17_200733_create_ledger_daily_summaries_table', 94),
(553, '2026_11_17_202804_create_ledger_journal_figures_table', 94),
(554, '2026_11_17_222805_add_product_status_date_index_to_reviews_table', 94),
(555, '2026_11_18_094747_add_earning_indexes_to_ledger_journal_figures_table', 94),
(556, '2026_11_18_113702_add_type_title_index_to_advanced_search_records_table', 94),
(557, '2026_11_18_114201_create_order_discount_daily_summaries_table', 94),
(558, '2026_11_18_114936_add_extra_discount_index_to_orders_table', 94),
(559, '2026_11_18_125923_replace_seller_index_on_advanced_search_records_table', 94),
(560, '2026_11_18_164423_add_product_id_index_to_refund_requests_table', 94),
(561, '2026_11_18_164424_add_search_indexes_to_loyalty_point_transactions_table', 94),
(562, '2026_11_18_164426_add_amount_index_to_withdraw_requests_table', 94),
(563, '2026_11_18_222718_add_per_type_fulltext_columns_to_advanced_search_records_table', 94),
(564, '2026_11_18_222719_drop_search_text_fulltext_from_advanced_search_records_table', 94),
(565, '2026_11_23_110000_add_discounted_max_price_to_products_wholesale', 94),
(566, '2026_11_23_120000_recompute_lowest_discounted_prices', 94),
(567, '2026_11_23_120000_restore_winners_cleared_from_claimed_auctions', 94),
(568, '2026_11_23_140000_add_lowest_variation_stock_to_products_retail_table', 94),
(569, '2026_11_24_120000_mark_delivered_cash_on_delivery_claims_paid', 94),
(570, '2026_11_24_130000_redate_legacy_order_deliveries', 94),
(571, '2026_11_24_130100_correct_pos_order_ledger', 94),
(572, '2026_11_24_150152_add_sold_qty_to_products_table', 94);

-- --------------------------------------------------------

--
-- Table structure for table `most_demandeds`
--

CREATE TABLE `most_demandeds` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `banner` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `sent_by` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'system',
  `sent_to` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'customer',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notification_count` int(11) NOT NULL DEFAULT '0',
  `image` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notification_messages`
--

CREATE TABLE `notification_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `key` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message` text COLLATE utf8mb4_unicode_ci,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `notification_messages`
--

INSERT INTO `notification_messages` (`id`, `business_module`, `user_type`, `key`, `message`, `status`, `created_at`, `updated_at`) VALUES
(1, 'retail', 'customer', 'order_pending_message', 'order pen message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(2, 'retail', 'customer', 'order_confirmation_message', 'Order con Message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(3, 'retail', 'customer', 'order_processing_message', 'Order pro Message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(4, 'retail', 'customer', 'out_for_delivery_message', 'Order ouut Message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(5, 'retail', 'customer', 'order_delivered_message', 'Order del Message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(6, 'retail', 'customer', 'order_returned_message', 'Order hh Message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(7, 'retail', 'customer', 'order_failed_message', 'Order fa Message', 0, '2023-10-30 11:02:55', '2026-06-16 10:16:42'),
(8, 'retail', 'customer', 'order_canceled', '', 0, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(9, 'retail', 'customer', 'order_refunded_message', 'customize your order refunded message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(10, 'retail', 'customer', 'refund_request_canceled_message', 'customize your refund request canceled message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(11, 'common', 'customer', 'message_from_delivery_man', 'customize your message from delivery man message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(12, 'common', 'customer', 'message_from_seller', 'customize your message from seller message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(13, 'common', 'customer', 'fund_added_by_admin_message', 'customize your fund added by admin message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(14, 'retail', 'seller', 'new_order_message', 'customize your new order message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(15, 'retail', 'seller', 'refund_request_message', 'customize your refund request message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(16, 'retail', 'seller', 'order_edit_message', 'customize your order edit message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(17, 'common', 'seller', 'withdraw_request_status_message', 'customize your withdraw request status message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(18, 'common', 'seller', 'message_from_customer', 'customize your message from customer message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(19, 'retail', 'seller', 'delivery_man_assign_by_admin_message', 'customize your delivery man assign by admin message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(20, 'retail', 'seller', 'order_delivered_message', 'customize your order delivered message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(21, 'retail', 'seller', 'order_canceled', 'customize your order canceled message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(22, 'retail', 'seller', 'order_refunded_message', 'customize your order refunded message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(23, 'retail', 'seller', 'refund_request_canceled_message', 'customize your refund request canceled message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(24, 'retail', 'seller', 'refund_request_status_changed_by_admin', 'customize your refund request status changed by admin message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(25, 'retail', 'delivery_man', 'new_order_assigned_message', '', 0, '2023-10-30 11:02:55', '2026-11-25 03:19:07'),
(26, 'retail', 'delivery_man', 'expected_delivery_date', '', 0, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(27, 'retail', 'delivery_man', 'delivery_man_charge', 'customize your delivery man charge message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(28, 'retail', 'delivery_man', 'order_canceled', 'customize your order canceled message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(29, 'retail', 'delivery_man', 'order_rescheduled_message', 'customize your order rescheduled message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(30, 'retail', 'delivery_man', 'order_edit_message', 'customize your order edit message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(31, 'common', 'delivery_man', 'message_from_seller', 'customize your message from seller message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(32, 'common', 'delivery_man', 'message_from_admin', 'customize your message from admin message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(33, 'common', 'delivery_man', 'message_from_customer', 'customize your message from customer message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(34, 'common', 'delivery_man', 'cash_collect_by_admin_message', 'customize your cash collect by admin message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(35, 'common', 'delivery_man', 'cash_collect_by_seller_message', 'customize your cash collect by seller message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(36, 'common', 'delivery_man', 'withdraw_request_status_message', 'customize your withdraw request status message message', 1, '2023-10-30 11:02:55', '2023-10-30 11:02:55'),
(37, 'retail', 'seller', 'product_request_approved_message', 'customize your product request approved message message', 1, '2024-02-19 08:35:38', '2024-02-19 08:35:38'),
(38, 'retail', 'seller', 'product_request_rejected_message', 'customize your product request rejected message message', 1, '2024-02-19 08:35:38', '2024-02-19 08:35:38'),
(39, 'common', 'customer', 'your_referred_customer_has_been_place_order', 'your referred customer has been place order', 1, '2025-07-16 09:12:47', '2025-07-16 09:12:47'),
(40, 'common', 'customer', 'your_referred_customer_order_has_been_delivered', 'your referred customer order has been delivered', 1, '2025-07-16 09:12:48', '2025-07-16 09:12:48'),
(41, 'retail', 'customer', 'order_edit_message', 'Order {orderId} edited', 1, '2026-02-17 03:36:26', '2026-02-17 03:36:26'),
(42, 'auction', 'customer', 'auction_went_live', 'An auction you joined is now live', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(43, 'auction', 'customer', 'auction_outbid', 'You have been outbid on an auction', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(44, 'auction', 'customer', 'auction_won', 'Congratulations! You won an auction', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(45, 'auction', 'customer', 'auction_participation_payment_verified', 'Your auction participation payment has been verified', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(46, 'auction', 'customer', 'auction_claim_payment_verified', 'Your auction claim payment has been verified', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(47, 'auction', 'customer', 'auction_commission_payment_verified', 'Your auction commission payment has been verified', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(48, 'auction', 'customer', 'auction_delivery_ready', 'Your auction item is ready for delivery', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(49, 'auction', 'customer', 'auction_delivery_on_the_way', 'Your auction item is on the way', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(50, 'auction', 'customer', 'auction_delivered', 'Your auction item has been delivered', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(51, 'auction', 'customer', 'auction_claim_expired', 'Your auction claim window has expired', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(52, 'auction', 'customer', 'auction_next_bidder', 'You can now claim the auction item', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(53, 'auction', 'customer', 'auction_approved', 'Your auction has been approved', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(54, 'auction', 'customer', 'auction_denied', 'Your auction has been denied', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(55, 'auction', 'customer', 'auction_expired_result', 'Your auction has ended', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(56, 'auction', 'customer', 'auction_new_participation', 'A new participant has joined your auction', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(57, 'auction', 'customer', 'auction_new_bid', 'A new bid has been placed on your auction', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(58, 'auction', 'customer', 'auction_item_claimed', 'Your auction item has been claimed', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(59, 'auction', 'customer', 'auction_claim_payment_verified_owner', 'The auction claim payment has been verified', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(60, 'auction', 'customer', 'auction_withdrawal_approved', 'Your auction withdrawal has been approved', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(61, 'auction', 'customer', 'auction_withdrawal_rejected', 'Your auction withdrawal has been rejected', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(62, 'auction', 'seller', 'auction_approved', 'Your auction has been approved', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(63, 'auction', 'seller', 'auction_denied', 'Your auction has been denied', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(64, 'auction', 'seller', 'auction_expired_result', 'Your auction has ended', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(65, 'auction', 'seller', 'auction_new_participation', 'A new participant has joined your auction', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(66, 'auction', 'seller', 'auction_new_bid', 'A new bid has been placed on your auction', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(67, 'auction', 'seller', 'auction_item_claimed', 'Your auction item has been claimed', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(68, 'auction', 'seller', 'auction_claim_payment_verified_owner', 'The auction claim payment has been verified', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(69, 'auction', 'seller', 'auction_withdrawal_approved', 'Your auction withdrawal has been approved', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(70, 'auction', 'seller', 'auction_withdrawal_rejected', 'Your auction withdrawal has been rejected', 1, '2026-06-16 10:16:43', '2026-06-16 10:16:43'),
(71, 'wholesale', 'customer', 'refund_request_message', 'Your refund request for order {orderId} has been received', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(72, 'wholesale', 'customer', 'refund_request_approved_message', 'Your refund request for order {orderId} has been approved', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(73, 'wholesale', 'customer', 'order_payment_confirmed_message', 'Payment for order {orderId} has been confirmed', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(74, 'wholesale', 'seller', 'order_confirmation_message', 'Order {orderId} has been confirmed', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(75, 'wholesale', 'seller', 'order_processing_message', 'Order {orderId} is being packaged', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(76, 'wholesale', 'seller', 'out_for_delivery_message', 'Order {orderId} is out for delivery', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(77, 'wholesale', 'seller', 'order_returned_message', 'Order {orderId} has been returned', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(78, 'wholesale', 'seller', 'order_failed_message', 'Order {orderId} failed to deliver', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(79, 'wholesale', 'seller', 'order_payment_confirmed_message', 'Payment for order {orderId} has been confirmed', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(80, 'wholesale', 'seller', 'campaign_join_request_approved_message', 'Your request to join the campaign has been approved', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(81, 'wholesale', 'seller', 'campaign_join_request_denied_message', 'Your request to join the campaign has been denied', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(82, 'wholesale', 'seller', 'new_product_review_message', 'A customer has reviewed one of your products', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(83, 'wholesale', 'delivery_man', 'order_processing_message', 'Order {orderId} is being packaged', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(84, 'wholesale', 'delivery_man', 'out_for_delivery_message', 'Order {orderId} is out for delivery', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(85, 'wholesale', 'delivery_man', 'order_delivered_message', 'Order {orderId} has been delivered', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(86, 'wholesale', 'delivery_man', 'order_paused_message', 'Order {orderId} has been paused', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(87, 'wholesale', 'delivery_man', 'order_resumed_message', 'Order {orderId} has been resumed', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(88, 'wholesale', 'delivery_man', 'order_payment_confirmed_message', 'Payment for order {orderId} has been confirmed', 1, '2026-11-25 03:18:27', '2026-11-25 03:18:27'),
(89, 'auction', 'customer', 'auction_refunded_to_wallet', 'Your auction payment has been refunded to your wallet', 1, '2026-11-25 03:19:07', '2026-11-25 03:19:07'),
(90, 'auction', 'seller', 'auction_refunded_to_wallet', 'Your auction payment has been refunded to your wallet', 1, '2026-11-25 03:19:07', '2026-11-25 03:19:07');

-- --------------------------------------------------------

--
-- Table structure for table `notification_seens`
--

CREATE TABLE `notification_seens` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `notification_id` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `oauth_access_tokens`
--

CREATE TABLE `oauth_access_tokens` (
  `id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint(20) DEFAULT NULL,
  `client_id` int(10) UNSIGNED NOT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `scopes` text COLLATE utf8mb4_unicode_ci,
  `revoked` tinyint(1) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `oauth_access_tokens`
--

INSERT INTO `oauth_access_tokens` (`id`, `user_id`, `client_id`, `name`, `scopes`, `revoked`, `created_at`, `updated_at`, `expires_at`) VALUES
('6840b7d4ed685bf2e0dc593affa0bd3b968065f47cc226d39ab09f1422b5a1d9666601f3f60a79c1', 98, 1, 'LaravelAuthApp', '[]', 1, '2021-07-05 09:25:41', '2021-07-05 09:25:41', '2022-07-05 15:25:41'),
('c42cdd5ae652b8b2cbac4f2f4b496e889e1a803b08672954c8bbe06722b54160e71dce3e02331544', 98, 1, 'LaravelAuthApp', '[]', 1, '2021-07-05 09:24:36', '2021-07-05 09:24:36', '2022-07-05 15:24:36');

-- --------------------------------------------------------

--
-- Table structure for table `oauth_auth_codes`
--

CREATE TABLE `oauth_auth_codes` (
  `id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint(20) NOT NULL,
  `client_id` int(10) UNSIGNED NOT NULL,
  `scopes` text COLLATE utf8mb4_unicode_ci,
  `revoked` tinyint(1) NOT NULL,
  `expires_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `oauth_clients`
--

CREATE TABLE `oauth_clients` (
  `id` int(10) UNSIGNED NOT NULL,
  `owner_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `owner_id` bigint(20) UNSIGNED DEFAULT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `secret` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `revoked` tinyint(1) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `provider` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `redirect_uris` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `grant_types` text COLLATE utf8mb4_unicode_ci NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `oauth_clients`
--

INSERT INTO `oauth_clients` (`id`, `owner_type`, `owner_id`, `name`, `secret`, `revoked`, `created_at`, `updated_at`, `provider`, `redirect_uris`, `grant_types`) VALUES
(1, NULL, NULL, '6amtech', '$2y$10$r6RYqOwg8nMOGeSxSKAnnO4kCRIFPTslZWNpa/OXV./Z8cj44iZaW', 0, '2020-10-21 18:27:22', '2020-10-21 18:27:22', NULL, '[\"http:\\/\\/localhost\"]', '[\"authorization_code\",\"implicit\",\"personal_access\",\"refresh_token\",\"urn:ietf:params:oauth:grant-type:device_code\"]');

-- --------------------------------------------------------

--
-- Table structure for table `oauth_refresh_tokens`
--

CREATE TABLE `oauth_refresh_tokens` (
  `id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `access_token_id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `revoked` tinyint(1) NOT NULL,
  `expires_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `offline_payments`
--

CREATE TABLE `offline_payments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` int(11) NOT NULL,
  `payment_info` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `offline_payment_methods`
--

CREATE TABLE `offline_payment_methods` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `method_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `method_fields` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `method_informations` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `orders`
--

CREATE TABLE `orders` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `customer_id` bigint(20) UNSIGNED DEFAULT NULL,
  `is_guest` tinyint(4) NOT NULL DEFAULT '0',
  `customer_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_status` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unpaid',
  `order_status` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `payment_method` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_ref` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_by` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_note` text COLLATE utf8mb4_unicode_ci,
  `order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `init_order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `edit_due_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `edit_return_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `total_tax_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax_type` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tax_model` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `paid_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `bring_change_amount` decimal(30,12) DEFAULT '0.000000000000',
  `bring_change_amount_currency` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `admin_commission` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `is_pause` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '0',
  `cause` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `coupon_code` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `coupon_discount_bearer` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'inhouse',
  `shipping_responsibility` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_method_id` bigint(20) NOT NULL DEFAULT '0',
  `shipping_cost` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `is_shipping_free` tinyint(1) NOT NULL DEFAULT '0',
  `order_group_id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'def-order-group',
  `verification_code` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '0',
  `verification_status` tinyint(4) NOT NULL DEFAULT '0',
  `seller_id` bigint(20) DEFAULT NULL,
  `seller_is` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_data` text COLLATE utf8mb4_unicode_ci,
  `delivery_man_id` bigint(20) DEFAULT NULL,
  `deliveryman_assigned_at` timestamp NULL DEFAULT NULL,
  `deliveryman_charge` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `expected_delivery_date` date DEFAULT NULL,
  `order_note` text COLLATE utf8mb4_unicode_ci,
  `billing_address` bigint(20) UNSIGNED DEFAULT NULL,
  `billing_address_data` text COLLATE utf8mb4_unicode_ci,
  `order_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'default_type',
  `extra_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `extra_discount_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `refer_and_earn_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `free_delivery_bearer` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `checked` tinyint(1) NOT NULL DEFAULT '0',
  `shipping_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_service_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `third_party_delivery_tracking_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `edited_status` tinyint(4) NOT NULL DEFAULT '0' COMMENT '0 = not edited, 1 = edited'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_daily_summaries`
--

CREATE TABLE `order_daily_summaries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `summary_date` date NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_is` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `order_status` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payment_status` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL,
  `order_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `refund_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `shipping_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `coupon_discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `item_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `refunded_item_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `item_discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `campaign_item_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `coupon_order_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `customer_order_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `item_line_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `item_order_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `item_quantity` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `item_discount_order_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `admin_in_house_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_commission_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_shipping_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_discount_given` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_order_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_shipping_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_discount_given` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_sellerwise_shipping_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_deliveryman_incentive` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_borne_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_last_order_at` timestamp NULL DEFAULT NULL,
  `accepted_refund_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `accepted_refund_order_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `expense_order_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `referral_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `cash_payment` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `wallet_payment` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `offline_payment` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `digital_payment` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `vendor_sale_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `expense_referral_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `expense_free_shipping_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `expense_inhouse_coupon_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `expense_admin_seller_coupon_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `expense_admin_other_coupon_discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_delivery_verifications`
--

CREATE TABLE `order_delivery_verifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) UNSIGNED NOT NULL,
  `image` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_details`
--

CREATE TABLE `order_details` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) DEFAULT NULL,
  `product_id` bigint(20) DEFAULT NULL,
  `seller_id` bigint(20) DEFAULT NULL,
  `campaign_id` bigint(20) UNSIGNED DEFAULT NULL,
  `promotion_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `promotion_id` bigint(20) UNSIGNED DEFAULT NULL,
  `promotion_title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `promotion_discount_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deal_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deal_id` bigint(20) UNSIGNED DEFAULT NULL,
  `deal_title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `digital_file_after_sell` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `product_details` longtext COLLATE utf8mb4_unicode_ci,
  `qty` int(11) NOT NULL DEFAULT '0',
  `price` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax_model` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'exclude',
  `delivery_status` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `payment_status` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unpaid',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `shipping_method_id` bigint(20) DEFAULT NULL,
  `variant` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `variation` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `discount_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_stock_decreased` tinyint(1) NOT NULL DEFAULT '1',
  `refund_request` int(11) NOT NULL DEFAULT '0',
  `refund_started_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_details_rewards`
--

CREATE TABLE `order_details_rewards` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) UNSIGNED NOT NULL,
  `order_details_id` bigint(20) UNSIGNED NOT NULL,
  `reward_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'coupon, loyalty_point and others',
  `reward_details` json DEFAULT NULL,
  `reward_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `reward_delivered` tinyint(4) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_discount_daily_summaries`
--

CREATE TABLE `order_discount_daily_summaries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `summary_date` date NOT NULL,
  `business_module` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_is` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `order_status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `discount_kind` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `order_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `sales` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_edit_histories`
--

CREATE TABLE `order_edit_histories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `u_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `order_id` bigint(20) UNSIGNED NOT NULL,
  `edit_by` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `edited_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `edited_user_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `order_due_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `order_due_payment_status` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'paid or unpaid',
  `order_due_payment_info` json DEFAULT NULL,
  `order_due_payment_method` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_due_transaction_ref` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_due_payment_note` text COLLATE utf8mb4_unicode_ci,
  `order_return_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `order_return_payment_status` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'pending or returned',
  `order_return_payment_method` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_return_payment_info` json DEFAULT NULL,
  `order_return_transaction_ref` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_return_payment_note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_expected_delivery_histories`
--

CREATE TABLE `order_expected_delivery_histories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) NOT NULL,
  `user_id` bigint(20) NOT NULL,
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expected_delivery_date` date NOT NULL,
  `cause` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_product_daily_summaries`
--

CREATE TABLE `order_product_daily_summaries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `summary_date` date NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_is` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `order_status` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `product_name` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `line_seller_id` bigint(20) UNSIGNED DEFAULT NULL,
  `order_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `quantity` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `sales` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `revenue` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `cost` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_status_histories`
--

CREATE TABLE `order_status_histories` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) NOT NULL,
  `user_id` bigint(20) NOT NULL,
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cause` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_taxes`
--

CREATE TABLE `order_taxes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tax_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tax_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tax_on` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tax_rate` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `before_tax_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `after_tax_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax_payer` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_id` bigint(20) UNSIGNED DEFAULT NULL,
  `order_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantity` int(11) DEFAULT '1',
  `tax_id` int(11) NOT NULL,
  `taxable_id` bigint(20) UNSIGNED DEFAULT NULL,
  `taxable_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `seller_id` int(11) DEFAULT NULL,
  `seller_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `system_tax_setup_id` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `tax_for` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT 'tax_for_orders'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_transactions`
--

CREATE TABLE `order_transactions` (
  `seller_id` bigint(20) NOT NULL,
  `shop_id` bigint(20) UNSIGNED DEFAULT NULL,
  `order_id` bigint(20) NOT NULL,
  `order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `seller_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_commission` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `received_by` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_charge` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `customer_id` bigint(20) DEFAULT NULL,
  `seller_is` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivered_by` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `payment_method` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_transaction_daily_summaries`
--

CREATE TABLE `order_transaction_daily_summaries` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `summary_date` date NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_is` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `transaction_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `seller_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_commission` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `password_resets`
--

CREATE TABLE `password_resets` (
  `identity` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` text COLLATE utf8mb4_unicode_ci,
  `otp_hit_count` tinyint(4) NOT NULL DEFAULT '0',
  `is_temp_blocked` tinyint(1) NOT NULL DEFAULT '0',
  `temp_block_time` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'customer',
  `id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payment_requests`
--

CREATE TABLE `payment_requests` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payer_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receiver_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `gateway_callback_url` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `success_hook` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `failure_hook` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway_reference` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `currency_code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'USD',
  `payment_method` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `additional_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `is_paid` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `payer_information` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `external_redirect_link` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receiver_information` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `attribute_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attribute` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_platform` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `unapplied_reason` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `unapplied_refunded_at` timestamp NULL DEFAULT NULL,
  `unapplied_refunded_by` bigint(20) UNSIGNED DEFAULT NULL,
  `unapplied_refund_reference` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `paytabs_invoices`
--

CREATE TABLE `paytabs_invoices` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) UNSIGNED NOT NULL,
  `result` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `response_code` int(10) UNSIGNED NOT NULL,
  `pt_invoice_id` int(10) UNSIGNED DEFAULT NULL,
  `amount` decimal(30,12) DEFAULT NULL,
  `currency` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_id` int(10) UNSIGNED DEFAULT NULL,
  `card_brand` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `card_first_six_digits` int(10) UNSIGNED DEFAULT NULL,
  `card_last_four_digits` int(10) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `personal_access_tokens`
--

CREATE TABLE `personal_access_tokens` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tokenable_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tokenable_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `abilities` text COLLATE utf8mb4_unicode_ci,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `phone_or_email_verifications`
--

CREATE TABLE `phone_or_email_verifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `phone_or_email` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token` text COLLATE utf8mb4_unicode_ci,
  `otp_hit_count` tinyint(4) NOT NULL DEFAULT '0',
  `is_temp_blocked` tinyint(1) NOT NULL DEFAULT '0',
  `temp_block_time` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `added_by` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_id` bigint(20) DEFAULT NULL,
  `shop_id` bigint(20) UNSIGNED DEFAULT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `slug` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `product_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'physical',
  `category_ids` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `category_id` bigint(20) UNSIGNED DEFAULT NULL,
  `sub_category_id` bigint(20) UNSIGNED DEFAULT NULL,
  `sub_sub_category_id` bigint(20) UNSIGNED DEFAULT NULL,
  `brand_id` bigint(20) DEFAULT NULL,
  `unit` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `images` longtext COLLATE utf8mb4_unicode_ci,
  `thumbnail` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `thumbnail_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `video_provider` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `video_url` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `video_file` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `video_file_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `colors` text COLLATE utf8mb4_unicode_ci,
  `attributes` text COLLATE utf8mb4_unicode_ci,
  `choice_options` text COLLATE utf8mb4_unicode_ci,
  `unit_price` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discounted_unit_price` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `tax_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tax_model` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'exclude',
  `discount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `discount_type` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `current_stock` int(11) DEFAULT NULL,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT '0.00',
  `rating_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `order_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `sold_qty` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `wishlist_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `minimum_order_qty` int(11) NOT NULL DEFAULT '1',
  `details` longtext COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `featured_status` tinyint(1) NOT NULL DEFAULT '1',
  `meta_title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_description` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_image` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `request_status` tinyint(1) NOT NULL DEFAULT '0',
  `denied_note` text COLLATE utf8mb4_unicode_ci,
  `shipping_cost` decimal(30,12) DEFAULT NULL,
  `multiply_qty` tinyint(1) DEFAULT NULL,
  `temp_shipping_cost` decimal(30,12) DEFAULT NULL,
  `is_shipping_cost_updated` tinyint(1) DEFAULT NULL,
  `code` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `products_retail`
--

CREATE TABLE `products_retail` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `digital_product_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `digital_file_ready` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `digital_file_ready_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `digital_product_file_types` longtext COLLATE utf8mb4_unicode_ci,
  `digital_product_extensions` longtext COLLATE utf8mb4_unicode_ci,
  `preview_file` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `preview_file_storage_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `preview_file_size` bigint(20) UNSIGNED DEFAULT NULL,
  `preview_file_mime_type` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `featured` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `flash_deal` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `color_image` text COLLATE utf8mb4_unicode_ci,
  `variation` text COLLATE utf8mb4_unicode_ci,
  `lowest_variation_stock` int(11) DEFAULT NULL,
  `purchase_price` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `products_wholesale`
--

CREATE TABLE `products_wholesale` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `reorder_level` int(11) DEFAULT NULL,
  `featured` tinyint(1) NOT NULL DEFAULT '0',
  `campaign_eligible` tinyint(1) NOT NULL DEFAULT '0',
  `discount_percentage` decimal(8,2) NOT NULL DEFAULT '0.00',
  `discounted_max_price` decimal(30,12) DEFAULT NULL,
  `previous_min_price` decimal(30,12) DEFAULT NULL,
  `previous_max_price` decimal(30,12) DEFAULT NULL,
  `price_dropped_at` timestamp NULL DEFAULT NULL,
  `previous_minimum_order_qty` int(11) DEFAULT NULL,
  `moq_reduced_at` timestamp NULL DEFAULT NULL,
  `variation_based_price` tinyint(1) NOT NULL DEFAULT '0',
  `quantity_based_price` tinyint(1) NOT NULL DEFAULT '0',
  `variation_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `price_setup` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `products_wholesale_attribute_images`
--

CREATE TABLE `products_wholesale_attribute_images` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `attribute_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attribute_id` bigint(20) DEFAULT NULL,
  `attribute_value` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `image` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `storage_type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public',
  `mark_as_additional_image` tinyint(1) NOT NULL DEFAULT '0',
  `position` int(11) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_category_facet_counts`
--

CREATE TABLE `product_category_facet_counts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `category_column` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category_id` bigint(20) UNSIGNED DEFAULT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` tinyint(4) NOT NULL,
  `request_status` tinyint(4) NOT NULL,
  `brand_id` bigint(20) DEFAULT NULL,
  `added_by` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_id` bigint(20) DEFAULT NULL,
  `product_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `product_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `discounted_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `non_zero_discount_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `review_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `rating_sum` bigint(20) NOT NULL DEFAULT '0',
  `positive_review_count` int(10) UNSIGNED NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_compares`
--

CREATE TABLE `product_compares` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL COMMENT 'customer_id',
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_faqs`
--

CREATE TABLE `product_faqs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `question` text COLLATE utf8mb4_unicode_ci,
  `answer` text COLLATE utf8mb4_unicode_ci,
  `priority` int(11) NOT NULL DEFAULT '1',
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_portfolio_counts`
--

CREATE TABLE `product_portfolio_counts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `added_by` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_id` bigint(20) DEFAULT NULL,
  `request_status` tinyint(4) DEFAULT NULL,
  `status` tinyint(4) DEFAULT NULL,
  `product_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_out_of_stock` tinyint(4) DEFAULT NULL,
  `product_count` int(10) UNSIGNED NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_recent_views`
--

CREATE TABLE `product_recent_views` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` int(11) DEFAULT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `user_id` int(11) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_seos`
--

CREATE TABLE `product_seos` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_follow` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_image_index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_archive` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_stocks`
--

CREATE TABLE `product_stocks` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `variant` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sku` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `price` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `qty` int(11) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_tag`
--

CREATE TABLE `product_tag` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `tag_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_views`
--

CREATE TABLE `product_views` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) UNSIGNED NOT NULL,
  `is_guest` tinyint(1) NOT NULL DEFAULT '0',
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `view_count` int(10) UNSIGNED NOT NULL DEFAULT '1',
  `viewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `publishing_houses`
--

CREATE TABLE `publishing_houses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `recent_searches`
--

CREATE TABLE `recent_searches` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `user_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `route_uri` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `route_full_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `keyword` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `response` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `referral_customers`
--

CREATE TABLE `referral_customers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) NOT NULL,
  `refer_by` bigint(20) NOT NULL,
  `ref_by_earning_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `customer_discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `customer_discount_amount_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `customer_discount_validity` int(11) NOT NULL DEFAULT '0',
  `customer_discount_validity_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registered_notify` tinyint(1) NOT NULL DEFAULT '0',
  `ordered_notify` tinyint(1) NOT NULL DEFAULT '0',
  `delivered_notify` tinyint(1) NOT NULL DEFAULT '0',
  `is_used` tinyint(1) NOT NULL DEFAULT '0',
  `is_used_by_refer` tinyint(1) NOT NULL DEFAULT '0',
  `is_checked` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `refund_requests`
--

CREATE TABLE `refund_requests` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_details_id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) UNSIGNED NOT NULL,
  `status` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `approved_count` tinyint(4) NOT NULL DEFAULT '0',
  `denied_count` tinyint(4) NOT NULL DEFAULT '0',
  `amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `admin_commission_share` decimal(30,12) DEFAULT NULL,
  `platform_coupon_share` decimal(30,12) DEFAULT NULL,
  `product_id` bigint(20) UNSIGNED NOT NULL,
  `order_id` bigint(20) UNSIGNED NOT NULL,
  `refund_reason` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `images` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `approved_note` longtext COLLATE utf8mb4_unicode_ci,
  `rejected_note` longtext COLLATE utf8mb4_unicode_ci,
  `payment_info` longtext COLLATE utf8mb4_unicode_ci,
  `payment_method` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_status` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `change_by` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `refund_statuses`
--

CREATE TABLE `refund_statuses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `refund_request_id` bigint(20) UNSIGNED DEFAULT NULL,
  `change_by` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `change_by_id` bigint(20) UNSIGNED DEFAULT NULL,
  `status` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message` longtext COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `report_exports`
--

CREATE TABLE `report_exports` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `owner_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `report` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `disk` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `path` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `row_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `file_size` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `failure_reason` text COLLATE utf8mb4_unicode_ci,
  `parameters` json DEFAULT NULL,
  `parameters_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `locale` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `restock_products`
--

CREATE TABLE `restock_products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` int(11) NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `variant` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `restock_product_customers`
--

CREATE TABLE `restock_product_customers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `restock_product_id` int(11) NOT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `variant` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `reviews`
--

CREATE TABLE `reviews` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `customer_id` bigint(20) NOT NULL,
  `delivery_man_id` bigint(20) DEFAULT NULL,
  `order_id` bigint(20) DEFAULT NULL,
  `comment` mediumtext COLLATE utf8mb4_unicode_ci,
  `attachment` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `rating` int(11) NOT NULL DEFAULT '0',
  `status` int(11) NOT NULL DEFAULT '1',
  `is_saved` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `review_replies`
--

CREATE TABLE `review_replies` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `review_id` int(11) NOT NULL,
  `added_by_id` int(11) DEFAULT NULL,
  `added_by` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'customer, seller, admin, deliveryman',
  `reply_text` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `robots_meta_contents`
--

CREATE TABLE `robots_meta_contents` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `page_title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `page_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `page_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_description` text COLLATE utf8mb4_unicode_ci,
  `meta_image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `canonicals_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_follow` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_image_index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_archive` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `search_functions`
--

CREATE TABLE `search_functions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `key` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `url` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `visible_for` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `search_functions`
--

INSERT INTO `search_functions` (`id`, `key`, `url`, `visible_for`, `created_at`, `updated_at`) VALUES
(1, 'Dashboard', 'admin/dashboard', 'admin', NULL, NULL),
(2, 'Order All', 'admin/orders/list/all', 'admin', NULL, NULL),
(3, 'Order Pending', 'admin/orders/list/pending', 'admin', NULL, NULL),
(4, 'Order Processed', 'admin/orders/list/processed', 'admin', NULL, NULL),
(5, 'Order Delivered', 'admin/orders/list/delivered', 'admin', NULL, NULL),
(6, 'Order Returned', 'admin/orders/list/returned', 'admin', NULL, NULL),
(7, 'Order Failed', 'admin/orders/list/failed', 'admin', NULL, NULL),
(8, 'Brand Add', 'admin/brand/add-new', 'admin', NULL, NULL),
(9, 'Brand List', 'admin/brand/list', 'admin', NULL, NULL),
(10, 'Banner', 'admin/banner/list', 'admin', NULL, NULL),
(11, 'Category', 'admin/category/view', 'admin', NULL, NULL),
(12, 'Sub Category', 'admin/category/sub-category/view', 'admin', NULL, NULL),
(13, 'Sub sub category', 'admin/category/sub-sub-category/view', 'admin', NULL, NULL),
(14, 'Attribute', 'admin/attribute/view', 'admin', NULL, NULL),
(15, 'Product', 'admin/product/list', 'admin', NULL, NULL),
(16, 'Promotion', 'admin/coupon/add-new', 'admin', NULL, NULL),
(17, 'Custom Role', 'admin/custom-role/create', 'admin', NULL, NULL),
(18, 'Employee', 'admin/employee/add-new', 'admin', NULL, NULL),
(19, 'Seller', 'admin/sellers/seller-list', 'admin', NULL, NULL),
(20, 'Contacts', 'admin/contact/list', 'admin', NULL, NULL),
(21, 'Flash Deal', 'admin/deal/flash', 'admin', NULL, NULL),
(22, 'Deal of the day', 'admin/deal/day', 'admin', NULL, NULL),
(23, 'Language', 'admin/business-settings/language', 'admin', NULL, NULL),
(24, 'Mail', 'admin/business-settings/mail', 'admin', NULL, NULL),
(25, 'Shipping method', 'admin/business-settings/shipping-method/add', 'admin', NULL, NULL),
(26, 'Currency', 'admin/currency/view', 'admin', NULL, NULL),
(27, 'Payment method', 'admin/business-settings/payment-method', 'admin', NULL, NULL),
(28, 'SMS Gateway', 'admin/business-settings/sms-gateway', 'admin', NULL, NULL),
(29, 'Support Ticket', 'admin/support-ticket/view', 'admin', NULL, NULL),
(30, 'FAQ', 'admin/helpTopic/list', 'admin', NULL, NULL),
(31, 'About Us', 'admin/business-settings/about-us', 'admin', NULL, NULL),
(32, 'Terms and Conditions', 'admin/business-settings/terms-condition', 'admin', NULL, NULL),
(33, 'Web Config', 'admin/business-settings/web-config', 'admin', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `sellers`
--

CREATE TABLE `sellers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `f_name` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `l_name` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(25) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'def.png',
  `email` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `is_verified` tinyint(1) NOT NULL DEFAULT '0',
  `verified_at` timestamp NULL DEFAULT NULL,
  `verified_by` bigint(20) UNSIGNED DEFAULT NULL,
  `verified_notice_seen_at` timestamp NULL DEFAULT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `bank_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `branch` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `account_no` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `holder_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `auth_token` text COLLATE utf8mb4_unicode_ci,
  `auth_token_expires_at` datetime DEFAULT NULL,
  `sales_commission_percentage` decimal(30,12) DEFAULT NULL,
  `gst` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cm_firebase_token` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cm_firebase_token_web` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pos_status` tinyint(1) NOT NULL DEFAULT '0',
  `minimum_order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `free_delivery_status` int(11) NOT NULL DEFAULT '0',
  `free_delivery_over_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `wholesale_free_delivery_status` int(11) NOT NULL DEFAULT '0',
  `wholesale_free_delivery_over_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `wholesale_minimum_order_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `wholesale_commission_percentage` decimal(30,12) DEFAULT NULL,
  `auction_commission_percentage` decimal(30,12) DEFAULT NULL,
  `stock_limit` int(11) NOT NULL DEFAULT '0',
  `wholesale_stock_limit` int(11) NOT NULL DEFAULT '0',
  `app_language` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en',
  `login_hit_count` tinyint(3) UNSIGNED NOT NULL DEFAULT '0',
  `is_temp_blocked` tinyint(1) NOT NULL DEFAULT '0',
  `temp_block_time` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `seller_wallets`
--

CREATE TABLE `seller_wallets` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) DEFAULT NULL,
  `total_earning` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `withdrawn` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `commission_given` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `commission_due` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `pending_withdraw` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `delivery_charge_earned` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `collected_cash` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `total_tax_collected` decimal(30,12) NOT NULL DEFAULT '0.000000000000'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `seo_meta_info`
--

CREATE TABLE `seo_meta_info` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seoable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seoable_id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_follow` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_image_index` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_archive` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_snippet_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_video_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_image_preview_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `shipping_addresses`
--

CREATE TABLE `shipping_addresses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) UNSIGNED DEFAULT NULL,
  `is_guest` tinyint(4) NOT NULL DEFAULT '0',
  `contact_person_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `address_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'home',
  `address` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `city` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `zip` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `state` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `country` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `latitude` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `longitude` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_billing` tinyint(1) DEFAULT NULL,
  `is_saved` tinyint(1) NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `shipping_methods`
--

CREATE TABLE `shipping_methods` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `creator_id` bigint(20) DEFAULT NULL,
  `creator_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cost` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `duration` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `context` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `shipping_methods`
--

INSERT INTO `shipping_methods` (`id`, `creator_id`, `creator_type`, `title`, `cost`, `duration`, `status`, `created_at`, `updated_at`, `context`) VALUES
(2, 1, 'admin', 'Company Vehicle', 5.000000000000, '2 Week', 1, '2021-05-25 20:57:04', '2021-05-25 20:57:04', 'retail');

-- --------------------------------------------------------

--
-- Table structure for table `shipping_types`
--

CREATE TABLE `shipping_types` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED DEFAULT NULL,
  `shipping_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `context` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `shops`
--

CREATE TABLE `shops` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) NOT NULL,
  `author_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'vendor' COMMENT 'vendor, admin',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en',
  `address` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contact` varchar(25) COLLATE utf8mb4_unicode_ci NOT NULL,
  `image` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'def.png',
  `image_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `bottom_banner` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bottom_banner_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `offer_banner` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `offer_banner_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `vacation_start_date` datetime DEFAULT NULL,
  `vacation_end_date` datetime DEFAULT NULL,
  `vacation_duration_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vacation_note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vacation_status` tinyint(4) NOT NULL DEFAULT '0',
  `vacation_modules` json DEFAULT NULL,
  `temporary_close` tinyint(4) NOT NULL DEFAULT '0',
  `wholesale_temporary_close` tinyint(4) NOT NULL DEFAULT '0',
  `auction_temporary_close` tinyint(4) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `banner` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `banner_storage_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `setup_guide` json DEFAULT NULL,
  `tax_identification_number` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tin_expire_date` date DEFAULT NULL,
  `tin_certificate` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tin_certificate_storage_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'public',
  `setup_guide_app` json DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `shops`
--

INSERT INTO `shops` (`id`, `seller_id`, `author_type`, `name`, `slug`, `address`, `contact`, `image`, `image_storage_type`, `bottom_banner`, `bottom_banner_storage_type`, `offer_banner`, `offer_banner_storage_type`, `vacation_start_date`, `vacation_end_date`, `vacation_duration_type`, `vacation_note`, `vacation_status`, `vacation_modules`, `temporary_close`, `wholesale_temporary_close`, `auction_temporary_close`, `created_at`, `updated_at`, `banner`, `banner_storage_type`, `setup_guide`, `tax_identification_number`, `tin_expire_date`, `tin_certificate`, `tin_certificate_storage_type`, `setup_guide_app`) VALUES
(1, 0, 'admin', '', '-5930', '', '000000000', '2021-03-02-603df1634614f.png', 'public', '', 'public', '', 'public', NULL, NULL, 'until_change', '', 0, NULL, 0, 0, 0, '2025-08-12 06:45:54', '2025-08-12 06:45:54', '', 'public', NULL, NULL, NULL, NULL, 'public', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `shop_followers`
--

CREATE TABLE `shop_followers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `shop_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL COMMENT 'Customer ID',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `shop_recent_views`
--

CREATE TABLE `shop_recent_views` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `shop_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `shop_tin_documents`
--

CREATE TABLE `shop_tin_documents` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `shop_id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tax_identification_number` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tin_expire_date` date DEFAULT NULL,
  `tin_certificate` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tin_certificate_storage_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `social_medias`
--

CREATE TABLE `social_medias` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `link` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `icon` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `active_status` int(11) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `social_medias`
--

INSERT INTO `social_medias` (`id`, `name`, `link`, `icon`, `active_status`, `status`, `created_at`, `updated_at`) VALUES
(1, 'twitter', 'https://www.w3schools.com/howto/howto_css_table_responsive.asp', 'fa fa-twitter', 1, 1, '2020-12-31 21:18:03', '2020-12-31 21:18:25'),
(2, 'linkedin', 'https://dev.6amtech.com/', 'fa fa-linkedin', 1, 1, '2021-02-27 16:23:01', '2021-02-27 16:23:05'),
(3, 'google-plus', 'https://dev.6amtech.com/', 'fa fa-google-plus-square', 1, 1, '2021-02-27 16:23:30', '2021-02-27 16:23:33'),
(4, 'pinterest', 'https://dev.6amtech.com/', 'fa fa-pinterest', 1, 1, '2021-02-27 16:24:14', '2021-02-27 16:24:26'),
(5, 'instagram', 'https://dev.6amtech.com/', 'fa fa-instagram', 1, 1, '2021-02-27 16:24:36', '2021-02-27 16:24:41'),
(6, 'facebook', 'facebook.com', 'fa fa-facebook', 1, 1, '2021-02-27 19:19:42', '2021-06-11 17:41:59');

-- --------------------------------------------------------

--
-- Table structure for table `soft_credentials`
--

CREATE TABLE `soft_credentials` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `key` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value` longtext COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `stock_clearance_products`
--

CREATE TABLE `stock_clearance_products` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `added_by` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `product_id` bigint(20) UNSIGNED DEFAULT NULL,
  `setup_id` bigint(20) UNSIGNED DEFAULT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `shop_id` bigint(20) UNSIGNED DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '0',
  `discount_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'percentage',
  `discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `stock_clearance_setups`
--

CREATE TABLE `stock_clearance_setups` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `setup_by` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `shop_id` bigint(20) UNSIGNED DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '0',
  `discount_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'percentage',
  `discount_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `offer_active_time` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `offer_active_range_start` time DEFAULT NULL,
  `offer_active_range_end` time DEFAULT NULL,
  `show_in_homepage` tinyint(1) NOT NULL DEFAULT '0',
  `show_in_homepage_once` tinyint(1) NOT NULL DEFAULT '0',
  `show_in_shop` tinyint(1) NOT NULL DEFAULT '1',
  `duration_start_date` timestamp NULL DEFAULT NULL,
  `duration_end_date` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `storages`
--

CREATE TABLE `storages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `data_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data_id` bigint(20) UNSIGNED NOT NULL,
  `key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `subscriptions`
--

CREATE TABLE `subscriptions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `email` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `support_tickets`
--

CREATE TABLE `support_tickets` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `customer_id` bigint(20) DEFAULT NULL,
  `subject` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `priority` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'low',
  `description` text COLLATE utf8mb4_unicode_ci,
  `attachment` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `reply` text COLLATE utf8mb4_unicode_ci,
  `status` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `support_ticket_convs`
--

CREATE TABLE `support_ticket_convs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `support_ticket_id` bigint(20) DEFAULT NULL,
  `admin_id` bigint(20) DEFAULT NULL,
  `customer_message` text COLLATE utf8mb4_unicode_ci,
  `attachment` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `admin_message` text COLLATE utf8mb4_unicode_ci,
  `position` int(11) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `system_tax_setups`
--

CREATE TABLE `system_tax_setups` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tax_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'order_wise',
  `country_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tax_payer` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'vendor',
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `tax_ids` tinytext COLLATE utf8mb4_unicode_ci,
  `is_default` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `is_included` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tags`
--

CREATE TABLE `tags` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tag` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `visit_count` bigint(20) UNSIGNED NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `taxables`
--

CREATE TABLE `taxables` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `taxable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `taxable_id` bigint(20) UNSIGNED NOT NULL,
  `tax_id` bigint(20) UNSIGNED NOT NULL,
  `system_tax_setup_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `tax_for` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT 'tax_for_orders'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `taxes`
--

CREATE TABLE `taxes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tax_rate` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `country_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'retail',
  `is_default` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tax_additional_setups`
--

CREATE TABLE `tax_additional_setups` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `system_tax_setup_id` bigint(20) UNSIGNED DEFAULT NULL,
  `tax_ids` tinytext COLLATE utf8mb4_unicode_ci,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tenant_domain_configs`
--

CREATE TABLE `tenant_domain_configs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `tenant_id` bigint(20) UNSIGNED DEFAULT NULL,
  `sub_tenant_id` bigint(20) UNSIGNED DEFAULT NULL,
  `type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'sub-domain or custom-domain',
  `domain` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_connected` tinyint(1) NOT NULL DEFAULT '0',
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `website_visibility` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `translations`
--

CREATE TABLE `translations` (
  `translationable_type` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `translationable_id` bigint(20) UNSIGNED NOT NULL,
  `locale` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `key` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value` longtext COLLATE utf8mb4_unicode_ci,
  `id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `f_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `l_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(25) COLLATE utf8mb4_unicode_ci NOT NULL,
  `image` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'def.png',
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `street_address` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `country` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `city` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `zip` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `house_no` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `apartment_no` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cm_firebase_token` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cm_firebase_token_web` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `payment_card_last_four` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_card_brand` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_card_fawry_token` text COLLATE utf8mb4_unicode_ci,
  `login_medium` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `social_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_phone_verified` tinyint(1) NOT NULL DEFAULT '0',
  `temporary_token` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_email_verified` tinyint(1) NOT NULL DEFAULT '0',
  `wallet_balance` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `loyalty_point` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `login_hit_count` tinyint(4) NOT NULL DEFAULT '0',
  `is_temp_blocked` tinyint(1) NOT NULL DEFAULT '0',
  `temp_block_time` timestamp NULL DEFAULT NULL,
  `referral_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referred_by` int(11) DEFAULT NULL,
  `app_language` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `name`, `f_name`, `l_name`, `phone`, `image`, `email`, `email_verified_at`, `password`, `remember_token`, `created_at`, `updated_at`, `street_address`, `country`, `city`, `zip`, `house_no`, `apartment_no`, `cm_firebase_token`, `cm_firebase_token_web`, `is_active`, `payment_card_last_four`, `payment_card_brand`, `payment_card_fawry_token`, `login_medium`, `social_id`, `is_phone_verified`, `temporary_token`, `is_email_verified`, `wallet_balance`, `loyalty_point`, `login_hit_count`, `is_temp_blocked`, `temp_block_time`, `referral_code`, `referred_by`, `app_language`) VALUES
(0, 'Walk-In Customer', 'Walk-In', 'Customer', '000000000000', 'def.png', 'walking@customer.com', NULL, '', NULL, NULL, '2026-11-25 03:19:07', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, NULL, NULL, NULL, NULL, NULL, 0, NULL, 0, 0.000000000000, 0.000000000000, 0, 0, NULL, NULL, NULL, 'en');

-- --------------------------------------------------------

--
-- Table structure for table `v2_sidebar_pins`
--

CREATE TABLE `v2_sidebar_pins` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `pin_id` varchar(512) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vendor_cash_collections`
--

CREATE TABLE `vendor_cash_collections` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL,
  `amount` decimal(30,12) NOT NULL,
  `collected_by` bigint(20) UNSIGNED DEFAULT NULL,
  `note` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vendor_commission_due_payments`
--

CREATE TABLE `vendor_commission_due_payments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL,
  `amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `order_commission_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `auction_commission_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `credited_amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `payment_method` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payment_info` text COLLATE utf8mb4_unicode_ci,
  `payment_status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reference` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_ref` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reviewed_by` bigint(20) UNSIGNED DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vendor_registration_reasons`
--

CREATE TABLE `vendor_registration_reasons` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `priority` tinyint(4) NOT NULL DEFAULT '1',
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `vendor_registration_reasons`
--

INSERT INTO `vendor_registration_reasons` (`id`, `title`, `description`, `priority`, `status`, `created_at`, `updated_at`) VALUES
(1, 'Millions of Users', 'Access a vast audience with millions of active users ready to buy your products.', 1, 1, NULL, NULL),
(2, 'Free Marketing', 'Benefit from our extensive, no-cost marketing efforts to boost your visibility and sales.', 2, 1, NULL, NULL),
(3, 'SEO Friendly', 'Enjoy enhanced search visibility with our SEO-friendly platform, driving more traffic to your listings.', 3, 1, NULL, NULL),
(4, '24/7 Support', 'Get round-the-clock support from our dedicated team to resolve any issues and assist you anytime.', 4, 1, NULL, NULL),
(5, 'Easy Onboarding', 'Start selling quickly with our user-friendly onboarding process designed to get you up and running fast.', 5, 1, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `vendor_tax_reports`
--

CREATE TABLE `vendor_tax_reports` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) UNSIGNED NOT NULL,
  `from_date` date NOT NULL,
  `to_date` date NOT NULL,
  `business_module` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_by` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vendor_withdraw_method_infos`
--

CREATE TABLE `vendor_withdraw_method_infos` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `withdraw_method_id` bigint(20) UNSIGNED NOT NULL,
  `method_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `method_info` json DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '0',
  `is_default` tinyint(1) DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Stand-in structure for view `wallet_transactions`
-- (See below for the actual view)
--
CREATE TABLE `wallet_transactions` (
`id` bigint(20) unsigned
,`user_id` bigint(21) unsigned
,`transaction_id` longtext
,`reference` longtext
,`transaction_type` longtext
,`business_module` varchar(64)
,`credit` decimal(53,12)
,`debit` decimal(30,12)
,`admin_bonus` decimal(52,12)
,`balance` decimal(53,12)
,`payment_method` varchar(64)
,`created_at` datetime
,`updated_at` datetime
);

-- --------------------------------------------------------

--
-- Table structure for table `wishlists`
--

CREATE TABLE `wishlists` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `customer_id` bigint(20) NOT NULL,
  `product_id` bigint(20) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `withdrawal_methods`
--

CREATE TABLE `withdrawal_methods` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `method_name` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `method_fields` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_default` tinyint(4) NOT NULL DEFAULT '0',
  `is_active` tinyint(4) NOT NULL DEFAULT '1',
  `vendor_status` tinyint(4) NOT NULL DEFAULT '0',
  `customer_status` tinyint(4) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `withdraw_requests`
--

CREATE TABLE `withdraw_requests` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `seller_id` bigint(20) DEFAULT NULL,
  `delivery_man_id` bigint(20) DEFAULT NULL,
  `admin_id` bigint(20) DEFAULT NULL,
  `amount` decimal(30,12) NOT NULL DEFAULT '0.000000000000',
  `withdrawal_method_id` bigint(20) UNSIGNED DEFAULT NULL,
  `withdrawal_method_fields` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `transaction_note` text COLLATE utf8mb4_unicode_ci,
  `approved` tinyint(1) NOT NULL DEFAULT '0',
  `request_method_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'system or vendor',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Structure for view `delivery_man_transactions`
--
DROP TABLE IF EXISTS `delivery_man_transactions`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `delivery_man_transactions`  AS SELECT `e`.`id` AS `id`, cast(`e`.`party_id` as unsigned) AS `delivery_man_id`, cast(coalesce(json_unquote(json_extract(`j`.`meta`,'$.collector_id')),(select `o`.`party_id` from `ledger_entries` `o` where ((`o`.`journal_id` = `j`.`id`) and (`o`.`party_type` = 'seller')) limit 1),'1') as unsigned) AS `user_id`, (convert(coalesce(json_unquote(json_extract(`j`.`meta`,'$.collected_by')),(case when isnull((select `o`.`party_id` from `ledger_entries` `o` where ((`o`.`journal_id` = `j`.`id`) and (`o`.`party_type` = 'seller')) limit 1)) then 'admin' else 'seller' end)) using utf8mb4) collate utf8mb4_unicode_ci) AS `user_type`, (convert(coalesce(json_unquote(json_extract(`j`.`meta`,'$.transaction_id')),`j`.`transaction_ref`,`j`.`number`) using utf8mb4) collate utf8mb4_unicode_ci) AS `transaction_id`, `e`.`debit` AS `debit`, `e`.`credit` AS `credit`, (convert('cash_in_hand' using utf8mb4) collate utf8mb4_unicode_ci) AS `transaction_type`, (select coalesce(sum((`p`.`credit` - `p`.`debit`)),0) from (`ledger_entries` `p` join `ledger_journals` `pj` on((`pj`.`id` = `p`.`journal_id`))) where ((`p`.`account_id` = `e`.`account_id`) and (`p`.`party_type` = `e`.`party_type`) and (`p`.`party_id` = `e`.`party_id`) and (`pj`.`event` = 'cash.collected') and isnull(`pj`.`reversal_of_id`) and (not(exists(select 1 from `ledger_journals` `r_pj` where (`r_pj`.`reversal_of_id` = `pj`.`id`)))) and ((`pj`.`occurred_at` < `j`.`occurred_at`) or ((`pj`.`occurred_at` = `j`.`occurred_at`) and (`p`.`id` <= `e`.`id`))))) AS `balance`, `j`.`occurred_at` AS `created_at`, `j`.`occurred_at` AS `updated_at` FROM ((`ledger_entries` `e` join `ledger_accounts` `a` on(((`a`.`id` = `e`.`account_id`) and (`a`.`code` = '1110')))) join `ledger_journals` `j` on((`j`.`id` = `e`.`journal_id`))) WHERE ((`e`.`party_type` = 'delivery_man') AND (`j`.`event` = 'cash.collected') AND isnull(`j`.`reversal_of_id`) AND (not(exists(select 1 from `ledger_journals` `r_j` where (`r_j`.`reversal_of_id` = `j`.`id`))))) ;

-- --------------------------------------------------------

--
-- Structure for view `wallet_transactions`
--
DROP TABLE IF EXISTS `wallet_transactions`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `wallet_transactions`  AS SELECT `e`.`id` AS `id`, cast(`e`.`party_id` as unsigned) AS `user_id`, (convert(coalesce(json_unquote(json_extract(`j`.`meta`,'$.wallet_transaction_id')),`j`.`transaction_ref`,`j`.`number`) using utf8mb4) collate utf8mb4_unicode_ci) AS `transaction_id`, (convert(coalesce(json_unquote(json_extract(`j`.`meta`,'$.reference')),(case `j`.`event` when 'referral.earned' then 'earned_by_referral' when 'order.paid' then (case when exists(select 1 from `orders` `o` where ((`o`.`id` = `j`.`source_id`) and (`o`.`order_type` = 'POS'))) then 'order_place_in_pos' else 'order payment' end) when 'refund.approved' then 'order_refund' when 'refund.paid_to_wallet' then 'order_refund' end)) using utf8mb4) collate utf8mb4_unicode_ci) AS `reference`, (convert(coalesce(json_unquote(json_extract(`j`.`meta`,'$.wallet_type')),(case `j`.`event` when 'order.paid' then 'order_place' when 'refund.approved' then 'order_refund' when 'refund.paid_to_wallet' then 'order_refund' when 'wallet.topup' then 'add_fund' when 'wallet.admin_credit' then 'add_fund_by_admin' when 'referral.earned' then 'add_fund_by_admin' when 'loyalty.converted' then 'loyalty_point' when 'order.edit_due_paid' then 'due_payment_for_order' when 'order.edit_returned' then 'return_order_amount_by_admin' when 'auction.entry_fee' then 'auction_entry_fee' when 'auction.claim_paid' then 'auction_claim_payment' when 'auction.commission_paid' then 'auction_commission_payment' when 'opening.balance' then 'opening_balance' when 'opening.alignment' then 'opening_balance' else `j`.`event` end)) using utf8mb4) collate utf8mb4_unicode_ci) AS `transaction_type`, `j`.`segment` AS `business_module`, (`e`.`credit` - (select coalesce(sum(`b`.`debit`),0) from `ledger_entries` `b` where ((`b`.`journal_id` = `j`.`id`) and (`b`.`tag` = 'bonus')))) AS `credit`, `e`.`debit` AS `debit`, (select coalesce(sum(`b`.`debit`),0) from `ledger_entries` `b` where ((`b`.`journal_id` = `j`.`id`) and (`b`.`tag` = 'bonus'))) AS `admin_bonus`, (select coalesce(sum((`p`.`credit` - `p`.`debit`)),0) from (`ledger_entries` `p` join `ledger_journals` `pj` on((`pj`.`id` = `p`.`journal_id`))) where ((`p`.`account_id` = `e`.`account_id`) and (`p`.`party_type` = `e`.`party_type`) and (`p`.`party_id` = `e`.`party_id`) and isnull(`pj`.`reversal_of_id`) and (not(exists(select 1 from `ledger_journals` `r_pj` where (`r_pj`.`reversal_of_id` = `pj`.`id`)))) and ((`pj`.`occurred_at` < `j`.`occurred_at`) or ((`pj`.`occurred_at` = `j`.`occurred_at`) and (`p`.`id` <= `e`.`id`))))) AS `balance`, `j`.`payment_method` AS `payment_method`, `j`.`occurred_at` AS `created_at`, `j`.`occurred_at` AS `updated_at` FROM ((`ledger_entries` `e` join `ledger_accounts` `a` on(((`a`.`id` = `e`.`account_id`) and (`a`.`code` = '2000')))) join `ledger_journals` `j` on((`j`.`id` = `e`.`journal_id`))) WHERE ((`e`.`party_type` = 'customer') AND (not((`e`.`party_id` like 'guest:%'))) AND isnull(`j`.`reversal_of_id`) AND (not(exists(select 1 from `ledger_journals` `r_j` where (`r_j`.`reversal_of_id` = `j`.`id`))))) ;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `addon_settings`
--
ALTER TABLE `addon_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `addon_settings_key_name_settings_type_unique` (`key_name`,`settings_type`);

--
-- Indexes for table `add_fund_bonus_categories`
--
ALTER TABLE `add_fund_bonus_categories`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `admins`
--
ALTER TABLE `admins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `admins_email_unique` (`email`);

--
-- Indexes for table `admin_roles`
--
ALTER TABLE `admin_roles`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `advanced_search_records`
--
ALTER TABLE `advanced_search_records`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `advanced_search_records_record_unique` (`record_type`,`record_id`),
  ADD KEY `advanced_search_records_reference_index` (`reference`),
  ADD KEY `advanced_search_records_title_index` (`title`),
  ADD KEY `advanced_search_records_type_title_index` (`record_type`,`title`,`seller_id`),
  ADD KEY `advanced_search_records_seller_title_index` (`record_type`,`seller_id`,`title`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_shared_text_fulltext` (`shared_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_products_text_fulltext` (`products_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_orders_text_fulltext` (`orders_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_reviews_text_fulltext` (`reviews_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_customers_text_fulltext` (`customers_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_refund_requests_text_fulltext` (`refund_requests_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_auction_entry_fee_payments_text_fulltext` (`auction_entry_fee_payments_text`);
ALTER TABLE `advanced_search_records` ADD FULLTEXT KEY `advanced_search_records_wallet_transactions_text_fulltext` (`wallet_transactions_text`);

--
-- Indexes for table `ai_chat_messages`
--
ALTER TABLE `ai_chat_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ai_chat_messages_session_id_created_at_index` (`session_id`,`created_at`);

--
-- Indexes for table `ai_chat_sessions`
--
ALTER TABLE `ai_chat_sessions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ai_chat_sessions_customer_id_last_activity_at_index` (`customer_id`,`last_activity_at`),
  ADD KEY `ai_chat_sessions_guest_id_last_activity_at_index` (`guest_id`,`last_activity_at`),
  ADD KEY `ai_chat_sessions_customer_scope_activity_index` (`customer_id`,`business_module`,`last_activity_at`),
  ADD KEY `ai_chat_sessions_guest_scope_activity_index` (`guest_id`,`business_module`,`last_activity_at`);

--
-- Indexes for table `ai_settings`
--
ALTER TABLE `ai_settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ai_setting_logs`
--
ALTER TABLE `ai_setting_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ai_setting_logs_seller_id_index` (`seller_id`);

--
-- Indexes for table `analytic_scripts`
--
ALTER TABLE `analytic_scripts`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `attachments`
--
ALTER TABLE `attachments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `attachments_attachable_type_attachable_id_index` (`attachable_type`,`attachable_id`);

--
-- Indexes for table `attributes`
--
ALTER TABLE `attributes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `attributes_scope_index` (`business_module`,`name`);

--
-- Indexes for table `auction_bids`
--
ALTER TABLE `auction_bids`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_bids_ranked` (`auction_product_id`,`is_withdraw_bid`,`bid_amount`,`id`),
  ADD KEY `idx_bids_claims` (`auction_product_id`,`is_withdraw_bid`,`claim_start_time`),
  ADD KEY `idx_bids_user` (`auction_product_id`,`user_id`,`is_withdraw_bid`),
  ADD KEY `idx_bids_user_rollback` (`auction_product_id`,`user_id`,`is_rollback_bid`),
  ADD KEY `ab_user_withdraw_idx` (`user_id`,`is_withdraw_bid`),
  ADD KEY `ab_created_at_idx` (`created_at`),
  ADD KEY `idx_auction_bids_bid_time_user_id` (`bid_time`,`user_id`);

--
-- Indexes for table `auction_bid_logs`
--
ALTER TABLE `auction_bid_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `abl_product_idx` (`auction_product_id`),
  ADD KEY `abl_user_idx` (`user_id`);

--
-- Indexes for table `auction_commission_payments`
--
ALTER TABLE `auction_commission_payments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `acp_owner_status_idx` (`owner_type`,`owner_id`,`payment_status`),
  ADD KEY `auction_commission_payments_auction_product_id_index` (`auction_product_id`);

--
-- Indexes for table `auction_edit_histories`
--
ALTER TABLE `auction_edit_histories`
  ADD PRIMARY KEY (`id`),
  ADD KEY `auction_edit_histories_auction_product_id_index` (`auction_product_id`),
  ADD KEY `auction_edit_histories_user_id_index` (`user_id`),
  ADD KEY `auction_edit_histories_previous_user_id_index` (`previous_user_id`);

--
-- Indexes for table `auction_entry_fees`
--
ALTER TABLE `auction_entry_fees`
  ADD PRIMARY KEY (`id`),
  ADD KEY `aef_product_idx` (`auction_product_id`);

--
-- Indexes for table `auction_notifications`
--
ALTER TABLE `auction_notifications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `auction_notifications_dedupe_key_unique` (`dedupe_key`),
  ADD KEY `idx_auction_notifications_receiver_is_read` (`receiver_type`,`receiver_id`,`is_read`),
  ADD KEY `auction_notifications_auction_product_id_index` (`auction_product_id`),
  ADD KEY `auction_notifications_user_id_index` (`user_id`);

--
-- Indexes for table `auction_participants`
--
ALTER TABLE `auction_participants`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `auction_participants_product_user_unique` (`auction_product_id`,`user_id`),
  ADD KEY `ap_user_idx` (`user_id`),
  ADD KEY `ap_created_at_idx` (`created_at`),
  ADD KEY `ap_paid_status_amount_idx` (`entry_fee_paid_status`,`entry_fee_paid_amount`),
  ADD KEY `ap_payment_status_idx` (`entry_fee_payment_status`);

--
-- Indexes for table `auction_products`
--
ALTER TABLE `auction_products`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `auction_products_slug_unique` (`slug`),
  ADD KEY `auction_products_status_start_time_end_time_index` (`status`,`start_time`,`end_time`),
  ADD KEY `auction_products_approval_status_status_index` (`approval_status`,`status`),
  ADD KEY `auction_products_category_id_status_index` (`category_id`,`status`),
  ADD KEY `auction_products_owner_type_owner_id_status_index` (`owner_type`,`owner_id`,`status`),
  ADD KEY `auction_products_shop_id_status_index` (`shop_id`,`status`),
  ADD KEY `auction_products_winner_user_id_status_index` (`winner_user_id`,`status`),
  ADD KEY `auction_products_winner_user_id_delivery_status_index` (`winner_user_id`,`delivery_status`),
  ADD KEY `auction_products_is_canceled_index` (`is_canceled`),
  ADD KEY `apr_brand_status_idx` (`brand_id`,`status`),
  ADD KEY `apr_end_time_idx` (`end_time`),
  ADD KEY `apr_start_time_idx` (`start_time`),
  ADD KEY `apr_starting_price_idx` (`starting_price`),
  ADD KEY `apr_delivery_status_idx` (`delivery_status`),
  ADD KEY `apr_current_status_idx` (`auction_current_status`,`end_time`),
  ADD KEY `apr_effective_price_idx` (`effective_price`),
  ADD KEY `apr_status_start_idx` (`auction_current_status`,`start_time`),
  ADD KEY `apr_name_idx` (`name`),
  ADD KEY `apr_trending_idx` (`total_bids`,`total_participants`,`total_views`,`current_highest_bid_amount`,`id`),
  ADD KEY `apr_owner_created_idx` (`owner_type`,`created_at`),
  ADD KEY `apr_bid_count_idx` (`total_bids`,`current_highest_bid_amount`,`id`);

--
-- Indexes for table `auction_product_tag`
--
ALTER TABLE `auction_product_tag`
  ADD PRIMARY KEY (`id`),
  ADD KEY `auction_product_tag_auction_product_id_tag_id_index` (`auction_product_id`,`tag_id`),
  ADD KEY `apt_tag_idx` (`tag_id`);

--
-- Indexes for table `auction_saved_products`
--
ALTER TABLE `auction_saved_products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `auction_saved_products_auction_product_id_index` (`auction_product_id`),
  ADD KEY `auction_saved_products_user_id_index` (`user_id`);

--
-- Indexes for table `auction_tags`
--
ALTER TABLE `auction_tags`
  ADD PRIMARY KEY (`id`),
  ADD KEY `auction_tags_tag_index` (`tag`);

--
-- Indexes for table `auction_transactions`
--
ALTER TABLE `auction_transactions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_transactions_payment` (`auction_product_id`,`type`,`payment_status`),
  ADD KEY `idx_transactions_user_payment` (`auction_product_id`,`user_id`,`type`,`payment_status`),
  ADD KEY `at_user_status_idx` (`user_id`,`payment_status`),
  ADD KEY `idx_auction_transactions_payment_status_id` (`payment_status`,`id`);

--
-- Indexes for table `auction_wallets`
--
ALTER TABLE `auction_wallets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `auction_wallets_owner_type_owner_id_unique` (`owner_type`,`owner_id`);

--
-- Indexes for table `auction_wallet_transactions`
--
ALTER TABLE `auction_wallet_transactions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `auction_wallet_transactions_credit_key_unique` (`credit_key`),
  ADD KEY `awt_owner_idx` (`owner_type`,`owner_id`,`id`),
  ADD KEY `awt_wallet_idx` (`auction_wallet_id`,`id`),
  ADD KEY `awt_auction_idx` (`auction_product_id`),
  ADD KEY `awt_reference_idx` (`reference`);

--
-- Indexes for table `auction_withdraws`
--
ALTER TABLE `auction_withdraws`
  ADD PRIMARY KEY (`id`),
  ADD KEY `auction_withdraws_owner_type_owner_id_status_index` (`owner_type`,`owner_id`,`status`),
  ADD KEY `auction_withdraws_auction_product_id_index` (`auction_product_id`);

--
-- Indexes for table `authors`
--
ALTER TABLE `authors`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `banners`
--
ALTER TABLE `banners`
  ADD PRIMARY KEY (`id`),
  ADD KEY `banners_scope_index` (`business_module`,`theme`,`banner_type`);

--
-- Indexes for table `billing_addresses`
--
ALTER TABLE `billing_addresses`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `blogs`
--
ALTER TABLE `blogs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `blogs_slug_unique` (`slug`),
  ADD KEY `blogs_category_id_index` (`category_id`);

--
-- Indexes for table `blog_categories`
--
ALTER TABLE `blog_categories`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `blog_categories_name_unique` (`name`),
  ADD UNIQUE KEY `blog_categories_slug_unique` (`slug`);

--
-- Indexes for table `blog_seos`
--
ALTER TABLE `blog_seos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `blog_seos_blog_id_index` (`blog_id`);

--
-- Indexes for table `blog_translations`
--
ALTER TABLE `blog_translations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `blog_translations_translation_id_index` (`translation_id`),
  ADD KEY `blog_translations_locale_index` (`locale`),
  ADD KEY `blog_translations_translation_type_translation_id_locale_index` (`translation_type`,`translation_id`,`locale`);

--
-- Indexes for table `brands`
--
ALTER TABLE `brands`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `brands_scope_slug_unique` (`business_module`,`slug`),
  ADD KEY `idx_brands_status` (`status`),
  ADD KEY `brands_scope_index` (`business_module`,`status`);

--
-- Indexes for table `builder_setups`
--
ALTER TABLE `builder_setups`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `builder_setups_scope_group_key_draft_unique` (`tenant_id`,`sub_tenant_id`,`group`,`key`,`is_draft`),
  ADD KEY `builder_setups_group_is_draft_index` (`group`,`is_draft`),
  ADD KEY `builder_setups_group_key_is_draft_index` (`group`,`key`,`is_draft`),
  ADD KEY `builder_setups_sub_tenant_id_group_is_draft_index` (`sub_tenant_id`,`group`,`is_draft`);

--
-- Indexes for table `business_pages`
--
ALTER TABLE `business_pages`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `business_pages_slug_unique` (`slug`);

--
-- Indexes for table `business_settings`
--
ALTER TABLE `business_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `business_settings_type_unique` (`type`);

--
-- Indexes for table `cache_locks`
--
ALTER TABLE `cache_locks`
  ADD PRIMARY KEY (`key`),
  ADD KEY `cache_locks_expiration_index` (`expiration`);

--
-- Indexes for table `campaigns`
--
ALTER TABLE `campaigns`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `campaigns_slug_unique` (`slug`),
  ADD KEY `campaigns_business_module_index` (`business_module`);

--
-- Indexes for table `campaign_shops`
--
ALTER TABLE `campaign_shops`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `campaign_shops_campaign_id_seller_id_unique` (`campaign_id`,`seller_id`),
  ADD KEY `campaign_shops_campaign_id_status_index` (`campaign_id`,`status`),
  ADD KEY `campaign_shops_seller_id_index` (`seller_id`);

--
-- Indexes for table `campaign_shop_products`
--
ALTER TABLE `campaign_shop_products`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `campaign_shop_products_campaign_shop_id_product_id_unique` (`campaign_shop_id`,`product_id`),
  ADD KEY `campaign_shop_products_product_id_index` (`product_id`);

--
-- Indexes for table `carts`
--
ALTER TABLE `carts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_carts_customer_product` (`customer_id`,`product_id`),
  ADD KEY `idx_carts_cart_group_id` (`cart_group_id`),
  ADD KEY `idx_carts_customer_id_is_guest` (`customer_id`,`is_guest`),
  ADD KEY `idx_carts_product_id` (`product_id`),
  ADD KEY `idx_carts_seller_id` (`seller_id`),
  ADD KEY `carts_scope_customer_index` (`business_module`,`customer_id`),
  ADD KEY `carts_campaign_index` (`campaign_id`);

--
-- Indexes for table `cart_shippings`
--
ALTER TABLE `cart_shippings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `cart_shippings_cart_group_id_index` (`cart_group_id`);

--
-- Indexes for table `categories`
--
ALTER TABLE `categories`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `categories_scope_slug_unique` (`business_module`,`slug`),
  ADD KEY `categories_scope_index` (`business_module`,`position`,`parent_id`),
  ADD KEY `idx_categories_parent_id_priority` (`parent_id`,`priority`),
  ADD KEY `idx_categories_home_status_position` (`home_status`,`position`);

--
-- Indexes for table `category_shipping_costs`
--
ALTER TABLE `category_shipping_costs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `csc_context_seller_category_unique` (`context`,`seller_id`,`category_id`);

--
-- Indexes for table `chattings`
--
ALTER TABLE `chattings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_chattings_admin_id_seen_notification` (`admin_id`,`seen_notification`),
  ADD KEY `idx_chattings_seller_id` (`seller_id`),
  ADD KEY `idx_chattings_shop_id` (`shop_id`),
  ADD KEY `idx_chattings_user_seller_seen` (`user_id`,`seller_id`,`seen_by_customer`),
  ADD KEY `idx_chattings_user_delivery_man_seen` (`user_id`,`delivery_man_id`,`seen_by_customer`),
  ADD KEY `idx_chattings_user_admin_seen` (`user_id`,`admin_id`,`seen_by_customer`),
  ADD KEY `idx_chattings_dm_user_seen` (`delivery_man_id`,`user_id`,`seen_by_delivery_man`),
  ADD KEY `idx_chattings_dm_seller_seen` (`delivery_man_id`,`seller_id`,`seen_by_delivery_man`),
  ADD KEY `idx_chattings_dm_admin_seen` (`delivery_man_id`,`admin_id`,`seen_by_delivery_man`),
  ADD KEY `chattings_scope_user_seller_index` (`business_module`,`user_id`,`seller_id`);

--
-- Indexes for table `colors`
--
ALTER TABLE `colors`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_colors_code` (`code`);

--
-- Indexes for table `contacts`
--
ALTER TABLE `contacts`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `coupons`
--
ALTER TABLE `coupons`
  ADD PRIMARY KEY (`id`),
  ADD KEY `coupons_scope_index` (`business_module`,`added_by`),
  ADD KEY `idx_coupons_customer_scope` (`business_module`,`status`,`customer_id`,`expire_date`),
  ADD KEY `idx_coupons_seller_scope` (`business_module`,`status`,`seller_id`,`expire_date`),
  ADD KEY `idx_coupons_code_bearer_status` (`code`,`coupon_bearer`,`status`),
  ADD KEY `idx_coupons_seller_id_created_at` (`seller_id`,`created_at`);

--
-- Indexes for table `courier_provider_addresses`
--
ALTER TABLE `courier_provider_addresses`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `courier_provider_addresses_lookup_unique` (`owner_type`,`owner_id`,`business_module`,`provider`,`environment`,`address_hash`),
  ADD KEY `courier_provider_addresses_provider_index` (`provider`);

--
-- Indexes for table `courier_provider_settings`
--
ALTER TABLE `courier_provider_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `courier_provider_settings_owner_provider_unique` (`owner_type`,`owner_id`,`business_module`,`provider`),
  ADD KEY `courier_provider_settings_is_active_index` (`is_active`);

--
-- Indexes for table `courier_shipments`
--
ALTER TABLE `courier_shipments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `courier_shipments_consignment_id_index` (`consignment_id`),
  ADD KEY `courier_shipments_host_order_reference_index` (`host_order_reference`),
  ADD KEY `courier_shipments_status_index` (`status`),
  ADD KEY `courier_shipments_owner_index` (`owner_type`,`owner_id`),
  ADD KEY `courier_shipments_superseded_at_index` (`superseded_at`),
  ADD KEY `courier_shipments_provider_consignment_id_index` (`provider`,`consignment_id`),
  ADD KEY `courier_shipments_created_at_index` (`created_at`),
  ADD KEY `courier_shipments_business_module_owner_index` (`business_module`,`owner_type`,`owner_id`);

--
-- Indexes for table `courier_tracking_events`
--
ALTER TABLE `courier_tracking_events`
  ADD PRIMARY KEY (`id`),
  ADD KEY `courier_tracking_events_courier_shipment_id_foreign` (`courier_shipment_id`),
  ADD KEY `courier_tracking_events_status_index` (`status`);

--
-- Indexes for table `courier_webhook_logs`
--
ALTER TABLE `courier_webhook_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `courier_webhook_logs_provider_index` (`provider`),
  ADD KEY `courier_webhook_logs_consignment_id_index` (`consignment_id`),
  ADD KEY `courier_webhook_logs_created_at_index` (`created_at`);

--
-- Indexes for table `currencies`
--
ALTER TABLE `currencies`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `customer_searches`
--
ALTER TABLE `customer_searches`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `customer_searches_customer_id_is_guest_keyword_unique` (`customer_id`,`is_guest`,`keyword`),
  ADD KEY `customer_searches_customer_id_searched_at_index` (`customer_id`,`searched_at`);

--
-- Indexes for table `deal_of_the_days`
--
ALTER TABLE `deal_of_the_days`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_deal_of_the_days_product_id` (`product_id`);

--
-- Indexes for table `deliveryman_notifications`
--
ALTER TABLE `deliveryman_notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_deliveryman_notifications_owner` (`delivery_man_id`,`id`);

--
-- Indexes for table `deliveryman_wallets`
--
ALTER TABLE `deliveryman_wallets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_deliveryman_wallets_delivery_man_id` (`delivery_man_id`);

--
-- Indexes for table `delivery_country_codes`
--
ALTER TABLE `delivery_country_codes`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `delivery_histories`
--
ALTER TABLE `delivery_histories`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_delivery_histories_order_deliveryman` (`order_id`,`deliveryman_id`);

--
-- Indexes for table `delivery_men`
--
ALTER TABLE `delivery_men`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_delivery_men_auth_token` (`auth_token`),
  ADD KEY `idx_delivery_men_phone` (`phone`),
  ADD KEY `idx_delivery_men_email` (`email`),
  ADD KEY `delivery_men_seller_id_index` (`seller_id`);

--
-- Indexes for table `delivery_zip_codes`
--
ALTER TABLE `delivery_zip_codes`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `digital_product_authors`
--
ALTER TABLE `digital_product_authors`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_dpa_author_product` (`author_id`,`product_id`),
  ADD KEY `digital_product_authors_product_id_index` (`product_id`);

--
-- Indexes for table `digital_product_otp_verifications`
--
ALTER TABLE `digital_product_otp_verifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `digital_product_otp_verifications_order_details_id_index` (`order_details_id`);

--
-- Indexes for table `digital_product_publishing_houses`
--
ALTER TABLE `digital_product_publishing_houses`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_dpph_house_product` (`publishing_house_id`,`product_id`),
  ADD KEY `digital_product_publishing_houses_product_id_index` (`product_id`);

--
-- Indexes for table `digital_product_variations`
--
ALTER TABLE `digital_product_variations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `digital_product_variations_product_id_index` (`product_id`);

--
-- Indexes for table `email_templates`
--
ALTER TABLE `email_templates`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `emergency_contacts`
--
ALTER TABLE `emergency_contacts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `emergency_contacts_user_id_index` (`user_id`);

--
-- Indexes for table `erp_api_tokens`
--
ALTER TABLE `erp_api_tokens`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `erp_api_tokens_api_key_unique` (`api_key`);

--
-- Indexes for table `erp_webhook_deliveries`
--
ALTER TABLE `erp_webhook_deliveries`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `erp_webhook_deliveries_token_key_unique` (`erp_api_token_id`,`idempotency_key`),
  ADD KEY `erp_webhook_deliveries_status_created_index` (`status`,`created_at`),
  ADD KEY `erp_webhook_deliveries_model_index` (`model_type`,`model_id`);

--
-- Indexes for table `error_logs`
--
ALTER TABLE `error_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `failed_jobs`
--
ALTER TABLE `failed_jobs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `flash_deals`
--
ALTER TABLE `flash_deals`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `flash_deals_slug_unique` (`slug`);

--
-- Indexes for table `flash_deal_products`
--
ALTER TABLE `flash_deal_products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_flash_deal_products_flash_deal_id_product_id` (`flash_deal_id`,`product_id`),
  ADD KEY `idx_flash_deal_products_product_id` (`product_id`);

--
-- Indexes for table `guest_users`
--
ALTER TABLE `guest_users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `guest_users_token_hash_unique` (`token_hash`);

--
-- Indexes for table `help_topics`
--
ALTER TABLE `help_topics`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `jobs`
--
ALTER TABLE `jobs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `jobs_queue_reserved_available_index` (`queue`,`reserved_at`,`available_at`);

--
-- Indexes for table `ledger_accounts`
--
ALTER TABLE `ledger_accounts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_accounts_code_unique` (`code`),
  ADD UNIQUE KEY `ledger_accounts_role_unique` (`role`),
  ADD KEY `ledger_accounts_parent_foreign` (`parent_id`),
  ADD KEY `ledger_accounts_type_index` (`type`);

--
-- Indexes for table `ledger_balances`
--
ALTER TABLE `ledger_balances`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_balances_row_unique` (`account_id`,`party_type`,`party_id`),
  ADD KEY `ledger_balances_party_index` (`party_type`,`party_id`);

--
-- Indexes for table `ledger_daily_summaries`
--
ALTER TABLE `ledger_daily_summaries`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_daily_summaries_dimensions_unique` (`summary_date`,`business_module`,`account_code`,`tag`,`origin`),
  ADD KEY `ledger_daily_summaries_module_date_index` (`business_module`,`summary_date`);

--
-- Indexes for table `ledger_entries`
--
ALTER TABLE `ledger_entries`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ledger_entries_account_date_index` (`account_id`,`occurred_at`),
  ADD KEY `ledger_entries_party_index` (`party_type`,`party_id`,`account_id`),
  ADD KEY `ledger_entries_reference_index` (`reference_type`,`reference_id`),
  ADD KEY `ledger_entries_segment_index` (`segment`,`account_id`,`occurred_at`),
  ADD KEY `ledger_entries_period_index` (`period`,`account_id`),
  ADD KEY `ledger_entries_tag_index` (`tag`),
  ADD KEY `ledger_entries_journal_amount_index` (`journal_id`,`account_id`,`debit`,`credit`),
  ADD KEY `ledger_entries_account_amount_index` (`account_id`,`debit`,`credit`);

--
-- Indexes for table `ledger_journals`
--
ALTER TABLE `ledger_journals`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_journals_key_unique` (`idempotency_key`),
  ADD UNIQUE KEY `ledger_journals_number_unique` (`number`),
  ADD UNIQUE KEY `ledger_journals_reversal_unique` (`reversal_of_id`),
  ADD KEY `ledger_journals_source_index` (`source_type`,`source_id`),
  ADD KEY `ledger_journals_event_index` (`event`),
  ADD KEY `ledger_journals_occurred_index` (`occurred_at`),
  ADD KEY `ledger_journals_period_index` (`period`),
  ADD KEY `ledger_journals_segment_index` (`segment`),
  ADD KEY `ledger_journals_origin_index` (`origin`),
  ADD KEY `ledger_journals_txref_index` (`transaction_ref`);

--
-- Indexes for table `ledger_journal_figures`
--
ALTER TABLE `ledger_journal_figures`
  ADD PRIMARY KEY (`journal_id`),
  ADD KEY `ledger_journal_figures_active_date_index` (`is_active`,`occurred_at`,`segment`,`event`,`origin`,`repeats_money`,`amount`),
  ADD KEY `ledger_journal_figures_source_index` (`source_type`,`source_id`,`event`),
  ADD KEY `ledger_journal_figures_vendor_line_index` (`is_active`,`has_vendor_line`,`occurred_at`,`segment`,`event`,`origin`,`source_type`,`source_id`,`vendor_line_amount`),
  ADD KEY `ledger_journal_figures_earning_flags_index` (`is_active`,`occurred_at`,`segment`,`event`,`origin`,`has_revenue_line`,`has_vendor_line`);

--
-- Indexes for table `ledger_outbox`
--
ALTER TABLE `ledger_outbox`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_outbox_idempotency_key_unique` (`idempotency_key`),
  ADD KEY `ledger_outbox_posted_at_next_attempt_at_index` (`posted_at`,`next_attempt_at`),
  ADD KEY `ledger_outbox_posted_at_attempts_index` (`posted_at`,`attempts`);

--
-- Indexes for table `ledger_periods`
--
ALTER TABLE `ledger_periods`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_periods_period_unique` (`period`),
  ADD KEY `ledger_periods_journal_foreign` (`closing_journal_id`);

--
-- Indexes for table `ledger_reconciliation_issues`
--
ALTER TABLE `ledger_reconciliation_issues`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ledger_reconciliation_issues_party_index` (`reconciler`,`party_type`,`party_id`),
  ADD KEY `ledger_reconciliation_issues_resolved_index` (`resolved_at`);

--
-- Indexes for table `ledger_sequences`
--
ALTER TABLE `ledger_sequences`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ledger_sequences_name_unique` (`name`);

--
-- Indexes for table `login_setups`
--
ALTER TABLE `login_setups`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `login_setups_key_unique` (`key`);

--
-- Indexes for table `loyalty_point_transactions`
--
ALTER TABLE `loyalty_point_transactions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `loyalty_point_transactions_user_scope_index` (`user_id`,`business_module`),
  ADD KEY `loyalty_point_transactions_transaction_id_index` (`transaction_id`),
  ADD KEY `loyalty_point_transactions_reference_index` (`reference`);

--
-- Indexes for table `migrations`
--
ALTER TABLE `migrations`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `most_demandeds`
--
ALTER TABLE `most_demandeds`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `notifications_scope_index` (`business_module`,`sent_to`,`status`);

--
-- Indexes for table `notification_messages`
--
ALTER TABLE `notification_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `notification_messages_scope_index` (`business_module`,`user_type`,`key`);

--
-- Indexes for table `notification_seens`
--
ALTER TABLE `notification_seens`
  ADD PRIMARY KEY (`id`),
  ADD KEY `notification_seens_notification_id_user_id_index` (`notification_id`,`user_id`),
  ADD KEY `notification_seens_seller_id_index` (`seller_id`);

--
-- Indexes for table `oauth_access_tokens`
--
ALTER TABLE `oauth_access_tokens`
  ADD PRIMARY KEY (`id`),
  ADD KEY `oauth_access_tokens_user_id_index` (`user_id`);

--
-- Indexes for table `oauth_auth_codes`
--
ALTER TABLE `oauth_auth_codes`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `oauth_clients`
--
ALTER TABLE `oauth_clients`
  ADD PRIMARY KEY (`id`),
  ADD KEY `oauth_clients_owner_type_owner_id_index` (`owner_type`,`owner_id`);

--
-- Indexes for table `oauth_refresh_tokens`
--
ALTER TABLE `oauth_refresh_tokens`
  ADD PRIMARY KEY (`id`),
  ADD KEY `oauth_refresh_tokens_access_token_id_index` (`access_token_id`);

--
-- Indexes for table `offline_payments`
--
ALTER TABLE `offline_payments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `offline_payments_order_id_index` (`order_id`);

--
-- Indexes for table `offline_payment_methods`
--
ALTER TABLE `offline_payment_methods`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `orders`
--
ALTER TABLE `orders`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_orders_seller_is_seller_id` (`seller_is`,`seller_id`),
  ADD KEY `idx_orders_status_created_at` (`order_status`,`created_at`),
  ADD KEY `idx_orders_customer_id_status` (`customer_id`,`order_status`),
  ADD KEY `idx_orders_edited_due` (`edited_status`,`edit_due_amount`),
  ADD KEY `idx_orders_edited_return` (`edited_status`,`edit_return_amount`),
  ADD KEY `idx_orders_payment_method_seller_is` (`payment_method`,`seller_is`),
  ADD KEY `idx_orders_seller_id_payment_status` (`seller_id`,`payment_status`),
  ADD KEY `idx_orders_deliveryman_status` (`delivery_man_id`,`order_status`),
  ADD KEY `idx_orders_created_at` (`created_at`),
  ADD KEY `idx_orders_payment_status` (`payment_status`),
  ADD KEY `idx_orders_order_type` (`order_type`),
  ADD KEY `idx_orders_is_guest` (`is_guest`),
  ADD KEY `idx_orders_coupon_code` (`coupon_code`),
  ADD KEY `idx_orders_checked` (`checked`),
  ADD KEY `idx_orders_transaction_ref` (`transaction_ref`),
  ADD KEY `idx_orders_order_group_id` (`order_group_id`),
  ADD KEY `idx_orders_shipping_responsibility` (`shipping_responsibility`),
  ADD KEY `orders_scope_status_index` (`business_module`,`order_status`,`created_at`),
  ADD KEY `idx_orders_delivery_man_payment_created` (`delivery_man_id`,`payment_status`,`created_at`),
  ADD KEY `idx_orders_customer_id_order_amount` (`customer_id`,`order_amount`),
  ADD KEY `idx_orders_created_participants` (`created_at`,`business_module`,`order_status`,`is_guest`,`customer_id`,`seller_is`,`seller_id`,`delivery_man_id`,`order_amount`),
  ADD KEY `idx_orders_module_status_created_amounts` (`business_module`,`order_status`,`created_at`,`seller_is`,`order_amount`,`payment_method`,`init_order_amount`),
  ADD KEY `orders_scope_seller_index` (`business_module`,`seller_id`,`order_status`,`seller_is`),
  ADD KEY `idx_orders_extra_discount_created` (`extra_discount`,`created_at`);

--
-- Indexes for table `order_daily_summaries`
--
ALTER TABLE `order_daily_summaries`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_daily_summaries_dimensions_unique` (`summary_date`,`business_module`,`seller_is`,`seller_id`,`order_status`,`payment_status`),
  ADD KEY `order_daily_summaries_scope_date_index` (`seller_is`,`business_module`,`summary_date`),
  ADD KEY `order_daily_summaries_seller_date_index` (`seller_id`,`summary_date`),
  ADD KEY `order_daily_summaries_seller_payment_date_index` (`seller_is`,`payment_status`,`summary_date`);

--
-- Indexes for table `order_delivery_verifications`
--
ALTER TABLE `order_delivery_verifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_delivery_verifications_order_id_index` (`order_id`);

--
-- Indexes for table `order_details`
--
ALTER TABLE `order_details`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_order_details_order_id_delivery_status` (`order_id`,`delivery_status`),
  ADD KEY `idx_order_details_seller_id_delivery_status` (`seller_id`,`delivery_status`),
  ADD KEY `idx_order_details_order_id_payment_status` (`order_id`,`payment_status`),
  ADD KEY `idx_order_details_delivery_status` (`delivery_status`),
  ADD KEY `idx_order_details_refund_request` (`refund_request`),
  ADD KEY `order_details_campaign_index` (`campaign_id`),
  ADD KEY `idx_order_details_product_id_delivery_status` (`product_id`,`delivery_status`,`qty`),
  ADD KEY `idx_order_details_delivered_product_amounts` (`delivery_status`,`product_id`,`refund_request`,`qty`,`price`,`discount`),
  ADD KEY `order_details_promotion_index` (`promotion_type`,`promotion_id`),
  ADD KEY `order_details_deal_index` (`deal_type`,`deal_id`),
  ADD KEY `idx_order_details_delivered_product_orders` (`delivery_status`,`product_id`,`order_id`,`qty`,`price`,`discount`),
  ADD KEY `idx_order_details_order_promotion_amounts` (`order_id`,`refund_request`,`promotion_type`,`deal_type`,`product_id`,`qty`,`price`,`discount`);

--
-- Indexes for table `order_details_rewards`
--
ALTER TABLE `order_details_rewards`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_details_rewards_order_id_order_details_id_index` (`order_id`,`order_details_id`);

--
-- Indexes for table `order_discount_daily_summaries`
--
ALTER TABLE `order_discount_daily_summaries`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_discount_daily_summaries_dimensions_unique` (`summary_date`,`business_module`,`seller_is`,`order_status`,`discount_kind`);

--
-- Indexes for table `order_edit_histories`
--
ALTER TABLE `order_edit_histories`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_edit_histories_u_id_unique` (`u_id`),
  ADD KEY `order_edit_histories_edited_user_id_index` (`edited_user_id`),
  ADD KEY `order_edit_histories_order_id_created_at_index` (`order_id`,`created_at`),
  ADD KEY `order_edit_histories_order_due_payment_status_order_id_index` (`order_due_payment_status`,`order_id`);

--
-- Indexes for table `order_expected_delivery_histories`
--
ALTER TABLE `order_expected_delivery_histories`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_expected_delivery_histories_order_id_index` (`order_id`);

--
-- Indexes for table `order_product_daily_summaries`
--
ALTER TABLE `order_product_daily_summaries`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_product_daily_summaries_dimensions_unique` (`summary_date`,`business_module`,`seller_is`,`seller_id`,`order_status`,`product_id`),
  ADD KEY `order_product_daily_summaries_date_status_product_index` (`summary_date`,`order_status`,`product_id`),
  ADD KEY `order_product_daily_summaries_seller_date_index` (`seller_id`,`summary_date`);

--
-- Indexes for table `order_status_histories`
--
ALTER TABLE `order_status_histories`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_order_status_histories_order_id` (`order_id`),
  ADD KEY `idx_order_status_histories_user_id` (`user_id`),
  ADD KEY `idx_order_status_histories_status_order_created` (`status`,`order_id`,`created_at`);

--
-- Indexes for table `order_taxes`
--
ALTER TABLE `order_taxes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_taxes_order_index` (`order_id`,`tax_for`),
  ADD KEY `order_taxes_taxable_index` (`taxable_type`(191),`taxable_id`,`tax_for`),
  ADD KEY `order_taxes_report_index` (`tax_for`,`order_type`,`created_at`);

--
-- Indexes for table `order_transactions`
--
ALTER TABLE `order_transactions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_order_transactions_seller_id_status_created_at` (`seller_id`,`status`,`created_at`),
  ADD KEY `idx_order_transactions_order_id` (`order_id`),
  ADD KEY `idx_order_transactions_shop_id` (`shop_id`),
  ADD KEY `idx_order_transactions_customer_id` (`customer_id`),
  ADD KEY `idx_order_transactions_created_at` (`created_at`);

--
-- Indexes for table `order_transaction_daily_summaries`
--
ALTER TABLE `order_transaction_daily_summaries`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_transaction_daily_summaries_dimensions_unique` (`summary_date`,`business_module`,`seller_is`,`seller_id`,`status`),
  ADD KEY `order_transaction_daily_summaries_scope_date_index` (`seller_is`,`business_module`,`summary_date`),
  ADD KEY `order_transaction_daily_summaries_seller_date_index` (`seller_id`,`summary_date`),
  ADD KEY `order_transaction_daily_summaries_seller_status_date_index` (`seller_is`,`status`,`summary_date`);

--
-- Indexes for table `password_resets`
--
ALTER TABLE `password_resets`
  ADD PRIMARY KEY (`id`),
  ADD KEY `password_resets_email_index` (`identity`),
  ADD KEY `idx_password_resets_user_type_identity` (`user_type`,`identity`);

--
-- Indexes for table `payment_requests`
--
ALTER TABLE `payment_requests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `payment_requests_method_gateway_reference_unique` (`payment_method`,`gateway_reference`),
  ADD KEY `payment_requests_attribute_id_index` (`attribute_id`),
  ADD KEY `payment_requests_transaction_id_index` (`transaction_id`),
  ADD KEY `payment_requests_unapplied_reason_refunded_at_index` (`unapplied_reason`,`unapplied_refunded_at`);

--
-- Indexes for table `paytabs_invoices`
--
ALTER TABLE `paytabs_invoices`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `personal_access_tokens`
--
ALTER TABLE `personal_access_tokens`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  ADD KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`);

--
-- Indexes for table `phone_or_email_verifications`
--
ALTER TABLE `phone_or_email_verifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_poev_phone_or_email` (`phone_or_email`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `products_slug_unique` (`slug`),
  ADD KEY `idx_products_added_by_user_id` (`added_by`,`user_id`),
  ADD KEY `idx_products_added_by_request_status` (`added_by`,`request_status`),
  ADD KEY `idx_products_brand_id_status` (`brand_id`,`status`),
  ADD KEY `idx_products_added_by_product_type_user` (`added_by`,`product_type`,`user_id`),
  ADD KEY `idx_products_current_stock` (`current_stock`),
  ADD KEY `idx_products_created_at` (`created_at`),
  ADD KEY `idx_products_code` (`code`),
  ADD KEY `idx_products_type_status_request` (`product_type`,`status`,`request_status`),
  ADD KEY `idx_products_user_id` (`user_id`),
  ADD KEY `products_scope_status_index` (`business_module`,`status`),
  ADD KEY `products_scope_owner_index` (`business_module`,`added_by`,`user_id`),
  ADD KEY `idx_products_status_created` (`status`,`created_at`),
  ADD KEY `idx_products_status_unit_price` (`status`,`unit_price`),
  ADD KEY `idx_products_status_category_created` (`status`,`category_id`,`created_at`),
  ADD KEY `idx_products_status_category_price` (`status`,`category_id`,`unit_price`),
  ADD KEY `idx_products_status_rating_avg` (`status`,`rating_avg`),
  ADD KEY `idx_products_status_order_count` (`status`,`order_count`),
  ADD KEY `idx_products_status_rating_count` (`status`,`rating_count`),
  ADD KEY `idx_products_module_added_by_id` (`business_module`,`added_by`,`id`),
  ADD KEY `idx_products_module_user_id` (`business_module`,`user_id`,`id`),
  ADD KEY `idx_products_module_request_status_id` (`business_module`,`request_status`,`id`),
  ADD KEY `products_shop_id_status_index` (`shop_id`,`status`),
  ADD KEY `idx_products_brand_id_visibility` (`brand_id`,`status`,`request_status`,`product_type`,`added_by`,`user_id`),
  ADD KEY `idx_products_business_module_created_at` (`business_module`,`created_at`),
  ADD KEY `idx_products_module_listing_visibility` (`business_module`,`status`,`request_status`,`brand_id`,`added_by`,`user_id`,`product_type`,`discount`),
  ADD KEY `idx_products_module_status_name` (`business_module`,`status`,`request_status`,`name`,`brand_id`,`added_by`,`user_id`,`product_type`,`discounted_unit_price`),
  ADD KEY `idx_products_module_status_discounted_price` (`business_module`,`status`,`request_status`,`discounted_unit_price`,`brand_id`,`added_by`,`user_id`,`product_type`),
  ADD KEY `idx_products_category_id_status` (`category_id`,`status`,`business_module`,`request_status`,`brand_id`,`added_by`,`user_id`,`product_type`,`discount`),
  ADD KEY `idx_products_sub_category_id_status` (`sub_category_id`,`status`,`business_module`,`request_status`,`brand_id`,`added_by`,`user_id`,`product_type`,`discount`),
  ADD KEY `idx_products_sub_sub_category_id_status` (`sub_sub_category_id`,`status`,`business_module`,`request_status`,`brand_id`,`added_by`,`user_id`,`product_type`,`discount`),
  ADD KEY `idx_products_type_owner_stock` (`product_type`,`added_by`,`business_module`,`user_id`,`current_stock`),
  ADD KEY `idx_products_module_owner_created` (`business_module`,`added_by`,`created_at`),
  ADD KEY `idx_products_wishlist_count` (`wishlist_count`,`id`),
  ADD KEY `idx_products_module_status_rating` (`business_module`,`status`,`request_status`,`rating_avg`,`rating_count`),
  ADD KEY `idx_products_module_request_wishlist` (`business_module`,`request_status`,`wishlist_count`,`added_by`,`user_id`),
  ADD KEY `idx_products_category_ids_module_owner` (`category_ids`,`business_module`,`added_by`,`user_id`),
  ADD KEY `idx_products_portfolio_shipping` (`business_module`,`added_by`,`user_id`,`request_status`,`status`,`product_type`,`current_stock`,`is_shipping_cost_updated`),
  ADD KEY `idx_products_status_sold_qty` (`status`,`sold_qty`);
ALTER TABLE `products` ADD FULLTEXT KEY `ft_products_name` (`name`);

--
-- Indexes for table `products_retail`
--
ALTER TABLE `products_retail`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `products_retail_product_id_unique` (`product_id`),
  ADD KEY `idx_products_retail_featured_product` (`featured`,`product_id`);

--
-- Indexes for table `products_wholesale`
--
ALTER TABLE `products_wholesale`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `products_wholesale_product_id_unique` (`product_id`),
  ADD KEY `products_wholesale_campaign_eligible_index` (`campaign_eligible`),
  ADD KEY `products_wholesale_discount_percentage_index` (`discount_percentage`),
  ADD KEY `products_wholesale_price_dropped_at_index` (`price_dropped_at`),
  ADD KEY `products_wholesale_moq_reduced_at_index` (`moq_reduced_at`),
  ADD KEY `idx_products_wholesale_discounted_max_price` (`discounted_max_price`,`product_id`);

--
-- Indexes for table `products_wholesale_attribute_images`
--
ALTER TABLE `products_wholesale_attribute_images`
  ADD PRIMARY KEY (`id`),
  ADD KEY `pai_wholesale_scope_index` (`product_id`,`attribute_type`);

--
-- Indexes for table `product_category_facet_counts`
--
ALTER TABLE `product_category_facet_counts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `product_category_facet_counts_category_index` (`category_column`,`category_id`),
  ADD KEY `product_category_facet_counts_owner_index` (`category_column`,`business_module`,`added_by`,`user_id`),
  ADD KEY `product_category_facet_counts_owner_figures_index` (`category_column`,`business_module`,`added_by`,`user_id`,`status`,`request_status`,`product_type`,`brand_id`,`product_count`,`review_count`,`rating_sum`,`positive_review_count`);

--
-- Indexes for table `product_compares`
--
ALTER TABLE `product_compares`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `product_compares_user_id_product_id_unique` (`user_id`,`product_id`);

--
-- Indexes for table `product_faqs`
--
ALTER TABLE `product_faqs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `product_faqs_wholesale_scope_index` (`product_id`,`priority`);

--
-- Indexes for table `product_portfolio_counts`
--
ALTER TABLE `product_portfolio_counts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `product_portfolio_counts_scope_index` (`business_module`,`added_by`,`user_id`);

--
-- Indexes for table `product_recent_views`
--
ALTER TABLE `product_recent_views`
  ADD PRIMARY KEY (`id`),
  ADD KEY `arv_user_product_idx` (`user_id`,`product_id`),
  ADD KEY `arv_product_idx` (`product_id`),
  ADD KEY `arv_user_updated_idx` (`user_id`,`updated_at`),
  ADD KEY `prv_user_module_updated_idx` (`user_id`,`business_module`,`updated_at`);

--
-- Indexes for table `product_seos`
--
ALTER TABLE `product_seos`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `product_seos_product_id_unique` (`product_id`);

--
-- Indexes for table `product_stocks`
--
ALTER TABLE `product_stocks`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_product_stocks_product_id` (`product_id`),
  ADD KEY `idx_product_stocks_product_qty` (`product_id`,`qty`);

--
-- Indexes for table `product_tag`
--
ALTER TABLE `product_tag`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_product_tag_product_id_tag_id` (`product_id`,`tag_id`),
  ADD KEY `idx_product_tag_tag_id` (`tag_id`);

--
-- Indexes for table `product_views`
--
ALTER TABLE `product_views`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `product_views_customer_id_is_guest_product_id_unique` (`customer_id`,`is_guest`,`product_id`),
  ADD KEY `product_views_viewed_at_index` (`viewed_at`);

--
-- Indexes for table `publishing_houses`
--
ALTER TABLE `publishing_houses`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `recent_searches`
--
ALTER TABLE `recent_searches`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `recent_searches_owner_uri_unique` (`user_type`,`user_id`,`route_uri`),
  ADD KEY `recent_searches_business_module_index` (`business_module`),
  ADD KEY `recent_searches_user_type_user_id_index` (`user_type`,`user_id`);

--
-- Indexes for table `referral_customers`
--
ALTER TABLE `referral_customers`
  ADD PRIMARY KEY (`id`),
  ADD KEY `referral_customers_user_id_index` (`user_id`);

--
-- Indexes for table `refund_requests`
--
ALTER TABLE `refund_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `refund_requests_order_details_id_index` (`order_details_id`),
  ADD KEY `refund_requests_order_id_index` (`order_id`),
  ADD KEY `refund_requests_customer_id_created_at_index` (`customer_id`,`created_at`),
  ADD KEY `refund_requests_order_id_status_index` (`order_id`,`status`),
  ADD KEY `refund_requests_product_id_index` (`product_id`);

--
-- Indexes for table `refund_statuses`
--
ALTER TABLE `refund_statuses`
  ADD PRIMARY KEY (`id`),
  ADD KEY `refund_statuses_refund_request_id_index` (`refund_request_id`);

--
-- Indexes for table `report_exports`
--
ALTER TABLE `report_exports`
  ADD PRIMARY KEY (`id`),
  ADD KEY `report_exports_owner_created_idx` (`owner_type`,`owner_id`,`created_at`),
  ADD KEY `report_exports_status_idx` (`status`),
  ADD KEY `report_exports_duplicate_idx` (`owner_type`,`owner_id`,`report`,`parameters_hash`,`status`);

--
-- Indexes for table `restock_products`
--
ALTER TABLE `restock_products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `restock_products_product_id_variant_index` (`product_id`,`variant`(191)),
  ADD KEY `idx_restock_products_module_updated` (`business_module`,`updated_at`);

--
-- Indexes for table `restock_product_customers`
--
ALTER TABLE `restock_product_customers`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_restock_product_customers_restock_product_id` (`restock_product_id`),
  ADD KEY `idx_restock_product_customers_customer_id` (`customer_id`);

--
-- Indexes for table `reviews`
--
ALTER TABLE `reviews`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_reviews_customer_product` (`customer_id`,`product_id`),
  ADD KEY `idx_reviews_order_id` (`order_id`),
  ADD KEY `idx_reviews_delivery_man_saved_updated` (`delivery_man_id`,`is_saved`,`updated_at`),
  ADD KEY `idx_reviews_delivery_man_id_status_rating` (`delivery_man_id`,`status`,`rating`),
  ADD KEY `idx_reviews_product_id_status` (`product_id`,`status`,`rating`,`delivery_man_id`),
  ADD KEY `idx_reviews_product_status_created_rating` (`product_id`,`status`,`created_at`,`rating`);

--
-- Indexes for table `review_replies`
--
ALTER TABLE `review_replies`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `review_replies_review_replier_unique` (`review_id`,`added_by`,`added_by_id`),
  ADD KEY `idx_review_replies_review_id` (`review_id`),
  ADD KEY `idx_review_replies_added_by_id` (`added_by_id`);

--
-- Indexes for table `robots_meta_contents`
--
ALTER TABLE `robots_meta_contents`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `search_functions`
--
ALTER TABLE `search_functions`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `sellers`
--
ALTER TABLE `sellers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `sellers_email_unique` (`email`),
  ADD KEY `idx_sellers_status` (`status`),
  ADD KEY `sellers_is_verified_index` (`is_verified`),
  ADD KEY `idx_sellers_auth_token` (`auth_token`(191)),
  ADD KEY `idx_sellers_phone` (`phone`);

--
-- Indexes for table `seller_wallets`
--
ALTER TABLE `seller_wallets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `seller_wallets_seller_id_unique` (`seller_id`);

--
-- Indexes for table `seo_meta_info`
--
ALTER TABLE `seo_meta_info`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `seo_meta_info_seoable_unique` (`seoable_type`,`seoable_id`);

--
-- Indexes for table `shipping_addresses`
--
ALTER TABLE `shipping_addresses`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_shipping_addresses_customer_id_is_guest` (`customer_id`,`is_guest`);

--
-- Indexes for table `shipping_methods`
--
ALTER TABLE `shipping_methods`
  ADD PRIMARY KEY (`id`),
  ADD KEY `shipping_methods_context_index` (`context`),
  ADD KEY `shipping_methods_creator_type_creator_id_index` (`creator_type`,`creator_id`);

--
-- Indexes for table `shipping_types`
--
ALTER TABLE `shipping_types`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `shipping_types_seller_id_context_unique` (`seller_id`,`context`),
  ADD KEY `shipping_types_context_index` (`context`);

--
-- Indexes for table `shops`
--
ALTER TABLE `shops`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `shops_slug_unique` (`slug`),
  ADD KEY `idx_shops_seller_id_author_type` (`seller_id`,`author_type`),
  ADD KEY `idx_shops_author_type` (`author_type`);

--
-- Indexes for table `shop_followers`
--
ALTER TABLE `shop_followers`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_shop_followers_shop_id_user_id` (`shop_id`,`user_id`),
  ADD KEY `idx_shop_followers_user_id` (`user_id`);

--
-- Indexes for table `shop_recent_views`
--
ALTER TABLE `shop_recent_views`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `shop_recent_views_user_shop_unique` (`user_id`,`shop_id`),
  ADD KEY `shop_recent_views_user_updated_index` (`user_id`,`updated_at`);

--
-- Indexes for table `shop_tin_documents`
--
ALTER TABLE `shop_tin_documents`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `shop_tin_documents_shop_id_business_module_unique` (`shop_id`,`business_module`);

--
-- Indexes for table `social_medias`
--
ALTER TABLE `social_medias`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `soft_credentials`
--
ALTER TABLE `soft_credentials`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `soft_credentials_key_unique` (`key`);

--
-- Indexes for table `stock_clearance_products`
--
ALTER TABLE `stock_clearance_products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `stock_clearance_products_product_id_is_active_index` (`product_id`,`is_active`),
  ADD KEY `stock_clearance_products_setup_id_index` (`setup_id`),
  ADD KEY `stock_clearance_products_shop_id_index` (`shop_id`);

--
-- Indexes for table `stock_clearance_setups`
--
ALTER TABLE `stock_clearance_setups`
  ADD PRIMARY KEY (`id`),
  ADD KEY `stock_clearance_setups_shop_id_index` (`shop_id`),
  ADD KEY `stock_clearance_setups_user_id_index` (`user_id`);

--
-- Indexes for table `storages`
--
ALTER TABLE `storages`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `storages_owner_key_unique` (`data_type`(191),`data_id`,`key`(64));

--
-- Indexes for table `subscriptions`
--
ALTER TABLE `subscriptions`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `support_tickets`
--
ALTER TABLE `support_tickets`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_support_tickets_customer_id_created_at` (`customer_id`,`created_at`),
  ADD KEY `support_tickets_scope_customer_status_index` (`business_module`,`customer_id`,`status`);

--
-- Indexes for table `support_ticket_convs`
--
ALTER TABLE `support_ticket_convs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_support_ticket_convs_ticket_id_created_at` (`support_ticket_id`,`created_at`);

--
-- Indexes for table `system_tax_setups`
--
ALTER TABLE `system_tax_setups`
  ADD PRIMARY KEY (`id`),
  ADD KEY `system_tax_setups_country_code_index` (`country_code`),
  ADD KEY `system_tax_setups_business_module_index` (`business_module`);

--
-- Indexes for table `tags`
--
ALTER TABLE `tags`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `taxables`
--
ALTER TABLE `taxables`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `taxables_owner_tax_unique` (`taxable_type`,`taxable_id`,`tax_id`,`tax_for`),
  ADD KEY `taxables_tax_for_index` (`tax_for`);

--
-- Indexes for table `taxes`
--
ALTER TABLE `taxes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `taxes_country_code_index` (`country_code`),
  ADD KEY `taxes_business_module_index` (`business_module`);

--
-- Indexes for table `tax_additional_setups`
--
ALTER TABLE `tax_additional_setups`
  ADD PRIMARY KEY (`id`),
  ADD KEY `tax_additional_setups_name_index` (`name`);

--
-- Indexes for table `tenant_domain_configs`
--
ALTER TABLE `tenant_domain_configs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `tenant_domain_configs_tenant_id_sub_tenant_id_index` (`tenant_id`,`sub_tenant_id`);

--
-- Indexes for table `translations`
--
ALTER TABLE `translations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `translations_translationable_id_index` (`translationable_id`),
  ADD KEY `translations_locale_index` (`locale`),
  ADD KEY `idx_translations_type_id_locale` (`translationable_type`,`translationable_id`,`locale`),
  ADD KEY `translations_type_locale_key_index` (`translationable_type`,`locale`,`key`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `users_email_unique` (`email`),
  ADD KEY `idx_users_referral_code` (`referral_code`),
  ADD KEY `idx_users_referred_by` (`referred_by`),
  ADD KEY `idx_users_phone` (`phone`),
  ADD KEY `users_login_medium_social_id_index` (`login_medium`,`social_id`),
  ADD KEY `idx_users_created_at_email` (`created_at`,`email`),
  ADD KEY `idx_users_created_at_id` (`created_at`,`id`),
  ADD KEY `idx_users_is_active_email` (`is_active`,`email`);

--
-- Indexes for table `v2_sidebar_pins`
--
ALTER TABLE `v2_sidebar_pins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `v2_sidebar_pins_unique` (`user_type`,`user_id`,`pin_id`);

--
-- Indexes for table `vendor_cash_collections`
--
ALTER TABLE `vendor_cash_collections`
  ADD PRIMARY KEY (`id`),
  ADD KEY `vendor_cash_collections_seller_id_index` (`seller_id`);

--
-- Indexes for table `vendor_commission_due_payments`
--
ALTER TABLE `vendor_commission_due_payments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `vendor_commission_due_payments_reference_unique` (`reference`),
  ADD KEY `vcdp_seller_status_idx` (`seller_id`,`payment_status`),
  ADD KEY `vcdp_status_id_idx` (`payment_status`,`id`);

--
-- Indexes for table `vendor_registration_reasons`
--
ALTER TABLE `vendor_registration_reasons`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `vendor_tax_reports`
--
ALTER TABLE `vendor_tax_reports`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `vendor_tax_reports_settings_unique` (`seller_id`,`from_date`,`to_date`,`business_module`,`group_by`),
  ADD KEY `vendor_tax_reports_seller_updated_idx` (`seller_id`,`updated_at`);

--
-- Indexes for table `vendor_withdraw_method_infos`
--
ALTER TABLE `vendor_withdraw_method_infos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `vendor_withdraw_method_infos_user_id_index` (`user_id`);

--
-- Indexes for table `wishlists`
--
ALTER TABLE `wishlists`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `idx_wishlists_customer_product` (`customer_id`,`product_id`),
  ADD KEY `idx_wishlists_product_id` (`product_id`),
  ADD KEY `idx_wishlists_created_at` (`created_at`);

--
-- Indexes for table `withdrawal_methods`
--
ALTER TABLE `withdrawal_methods`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `withdraw_requests`
--
ALTER TABLE `withdraw_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_withdraw_requests_dm_approved_created` (`delivery_man_id`,`approved`,`created_at`),
  ADD KEY `withdraw_requests_seller_id_approved_index` (`seller_id`,`approved`),
  ADD KEY `withdraw_requests_amount_index` (`amount`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `add_fund_bonus_categories`
--
ALTER TABLE `add_fund_bonus_categories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admins`
--
ALTER TABLE `admins`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_roles`
--
ALTER TABLE `admin_roles`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `advanced_search_records`
--
ALTER TABLE `advanced_search_records`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=931;

--
-- AUTO_INCREMENT for table `ai_chat_messages`
--
ALTER TABLE `ai_chat_messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ai_chat_sessions`
--
ALTER TABLE `ai_chat_sessions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ai_settings`
--
ALTER TABLE `ai_settings`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ai_setting_logs`
--
ALTER TABLE `ai_setting_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `analytic_scripts`
--
ALTER TABLE `analytic_scripts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `attachments`
--
ALTER TABLE `attachments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `attributes`
--
ALTER TABLE `attributes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_bids`
--
ALTER TABLE `auction_bids`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_bid_logs`
--
ALTER TABLE `auction_bid_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_commission_payments`
--
ALTER TABLE `auction_commission_payments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_edit_histories`
--
ALTER TABLE `auction_edit_histories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_entry_fees`
--
ALTER TABLE `auction_entry_fees`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_notifications`
--
ALTER TABLE `auction_notifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_participants`
--
ALTER TABLE `auction_participants`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_products`
--
ALTER TABLE `auction_products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=100001;

--
-- AUTO_INCREMENT for table `auction_product_tag`
--
ALTER TABLE `auction_product_tag`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_saved_products`
--
ALTER TABLE `auction_saved_products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_tags`
--
ALTER TABLE `auction_tags`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_transactions`
--
ALTER TABLE `auction_transactions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_wallets`
--
ALTER TABLE `auction_wallets`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_wallet_transactions`
--
ALTER TABLE `auction_wallet_transactions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `auction_withdraws`
--
ALTER TABLE `auction_withdraws`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `authors`
--
ALTER TABLE `authors`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `banners`
--
ALTER TABLE `banners`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `billing_addresses`
--
ALTER TABLE `billing_addresses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `blogs`
--
ALTER TABLE `blogs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `blog_categories`
--
ALTER TABLE `blog_categories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `blog_seos`
--
ALTER TABLE `blog_seos`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `blog_translations`
--
ALTER TABLE `blog_translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `brands`
--
ALTER TABLE `brands`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `builder_setups`
--
ALTER TABLE `builder_setups`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `business_pages`
--
ALTER TABLE `business_pages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `business_settings`
--
ALTER TABLE `business_settings`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=272;

--
-- AUTO_INCREMENT for table `campaigns`
--
ALTER TABLE `campaigns`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `campaign_shops`
--
ALTER TABLE `campaign_shops`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `campaign_shop_products`
--
ALTER TABLE `campaign_shop_products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `carts`
--
ALTER TABLE `carts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `cart_shippings`
--
ALTER TABLE `cart_shippings`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `categories`
--
ALTER TABLE `categories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `category_shipping_costs`
--
ALTER TABLE `category_shipping_costs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `chattings`
--
ALTER TABLE `chattings`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `colors`
--
ALTER TABLE `colors`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=144;

--
-- AUTO_INCREMENT for table `contacts`
--
ALTER TABLE `contacts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `coupons`
--
ALTER TABLE `coupons`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `courier_provider_addresses`
--
ALTER TABLE `courier_provider_addresses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `courier_provider_settings`
--
ALTER TABLE `courier_provider_settings`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `courier_shipments`
--
ALTER TABLE `courier_shipments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `courier_tracking_events`
--
ALTER TABLE `courier_tracking_events`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `courier_webhook_logs`
--
ALTER TABLE `courier_webhook_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `currencies`
--
ALTER TABLE `currencies`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `customer_searches`
--
ALTER TABLE `customer_searches`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `deal_of_the_days`
--
ALTER TABLE `deal_of_the_days`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `deliveryman_notifications`
--
ALTER TABLE `deliveryman_notifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `deliveryman_wallets`
--
ALTER TABLE `deliveryman_wallets`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `delivery_country_codes`
--
ALTER TABLE `delivery_country_codes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `delivery_histories`
--
ALTER TABLE `delivery_histories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `delivery_men`
--
ALTER TABLE `delivery_men`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `delivery_zip_codes`
--
ALTER TABLE `delivery_zip_codes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `digital_product_authors`
--
ALTER TABLE `digital_product_authors`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `digital_product_otp_verifications`
--
ALTER TABLE `digital_product_otp_verifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `digital_product_publishing_houses`
--
ALTER TABLE `digital_product_publishing_houses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `digital_product_variations`
--
ALTER TABLE `digital_product_variations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `email_templates`
--
ALTER TABLE `email_templates`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `emergency_contacts`
--
ALTER TABLE `emergency_contacts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `erp_api_tokens`
--
ALTER TABLE `erp_api_tokens`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `erp_webhook_deliveries`
--
ALTER TABLE `erp_webhook_deliveries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `error_logs`
--
ALTER TABLE `error_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `failed_jobs`
--
ALTER TABLE `failed_jobs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `flash_deals`
--
ALTER TABLE `flash_deals`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `flash_deal_products`
--
ALTER TABLE `flash_deal_products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `guest_users`
--
ALTER TABLE `guest_users`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `help_topics`
--
ALTER TABLE `help_topics`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `jobs`
--
ALTER TABLE `jobs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_accounts`
--
ALTER TABLE `ledger_accounts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `ledger_balances`
--
ALTER TABLE `ledger_balances`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_daily_summaries`
--
ALTER TABLE `ledger_daily_summaries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_entries`
--
ALTER TABLE `ledger_entries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_journals`
--
ALTER TABLE `ledger_journals`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_outbox`
--
ALTER TABLE `ledger_outbox`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_periods`
--
ALTER TABLE `ledger_periods`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_reconciliation_issues`
--
ALTER TABLE `ledger_reconciliation_issues`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_sequences`
--
ALTER TABLE `ledger_sequences`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `login_setups`
--
ALTER TABLE `login_setups`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `loyalty_point_transactions`
--
ALTER TABLE `loyalty_point_transactions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `migrations`
--
ALTER TABLE `migrations`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=573;

--
-- AUTO_INCREMENT for table `most_demandeds`
--
ALTER TABLE `most_demandeds`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notification_messages`
--
ALTER TABLE `notification_messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=91;

--
-- AUTO_INCREMENT for table `notification_seens`
--
ALTER TABLE `notification_seens`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `oauth_clients`
--
ALTER TABLE `oauth_clients`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `offline_payments`
--
ALTER TABLE `offline_payments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `offline_payment_methods`
--
ALTER TABLE `offline_payment_methods`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `orders`
--
ALTER TABLE `orders`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=100001;

--
-- AUTO_INCREMENT for table `order_daily_summaries`
--
ALTER TABLE `order_daily_summaries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_delivery_verifications`
--
ALTER TABLE `order_delivery_verifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_details`
--
ALTER TABLE `order_details`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_details_rewards`
--
ALTER TABLE `order_details_rewards`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_discount_daily_summaries`
--
ALTER TABLE `order_discount_daily_summaries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_edit_histories`
--
ALTER TABLE `order_edit_histories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_expected_delivery_histories`
--
ALTER TABLE `order_expected_delivery_histories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_product_daily_summaries`
--
ALTER TABLE `order_product_daily_summaries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_status_histories`
--
ALTER TABLE `order_status_histories`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_taxes`
--
ALTER TABLE `order_taxes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_transactions`
--
ALTER TABLE `order_transactions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_transaction_daily_summaries`
--
ALTER TABLE `order_transaction_daily_summaries`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `password_resets`
--
ALTER TABLE `password_resets`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `paytabs_invoices`
--
ALTER TABLE `paytabs_invoices`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `personal_access_tokens`
--
ALTER TABLE `personal_access_tokens`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `phone_or_email_verifications`
--
ALTER TABLE `phone_or_email_verifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `products_retail`
--
ALTER TABLE `products_retail`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `products_wholesale`
--
ALTER TABLE `products_wholesale`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `products_wholesale_attribute_images`
--
ALTER TABLE `products_wholesale_attribute_images`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_category_facet_counts`
--
ALTER TABLE `product_category_facet_counts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_compares`
--
ALTER TABLE `product_compares`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_faqs`
--
ALTER TABLE `product_faqs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_portfolio_counts`
--
ALTER TABLE `product_portfolio_counts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_recent_views`
--
ALTER TABLE `product_recent_views`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_seos`
--
ALTER TABLE `product_seos`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_stocks`
--
ALTER TABLE `product_stocks`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_tag`
--
ALTER TABLE `product_tag`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_views`
--
ALTER TABLE `product_views`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `publishing_houses`
--
ALTER TABLE `publishing_houses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `recent_searches`
--
ALTER TABLE `recent_searches`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `referral_customers`
--
ALTER TABLE `referral_customers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `refund_requests`
--
ALTER TABLE `refund_requests`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `refund_statuses`
--
ALTER TABLE `refund_statuses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `report_exports`
--
ALTER TABLE `report_exports`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `restock_products`
--
ALTER TABLE `restock_products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `restock_product_customers`
--
ALTER TABLE `restock_product_customers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `reviews`
--
ALTER TABLE `reviews`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `review_replies`
--
ALTER TABLE `review_replies`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `robots_meta_contents`
--
ALTER TABLE `robots_meta_contents`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `search_functions`
--
ALTER TABLE `search_functions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=34;

--
-- AUTO_INCREMENT for table `sellers`
--
ALTER TABLE `sellers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `seller_wallets`
--
ALTER TABLE `seller_wallets`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `seo_meta_info`
--
ALTER TABLE `seo_meta_info`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `shipping_addresses`
--
ALTER TABLE `shipping_addresses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `shipping_methods`
--
ALTER TABLE `shipping_methods`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `shipping_types`
--
ALTER TABLE `shipping_types`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `shops`
--
ALTER TABLE `shops`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `shop_followers`
--
ALTER TABLE `shop_followers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `shop_recent_views`
--
ALTER TABLE `shop_recent_views`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `shop_tin_documents`
--
ALTER TABLE `shop_tin_documents`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `social_medias`
--
ALTER TABLE `social_medias`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `soft_credentials`
--
ALTER TABLE `soft_credentials`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_clearance_products`
--
ALTER TABLE `stock_clearance_products`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_clearance_setups`
--
ALTER TABLE `stock_clearance_setups`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `storages`
--
ALTER TABLE `storages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `subscriptions`
--
ALTER TABLE `subscriptions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `support_tickets`
--
ALTER TABLE `support_tickets`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `support_ticket_convs`
--
ALTER TABLE `support_ticket_convs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `system_tax_setups`
--
ALTER TABLE `system_tax_setups`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `tags`
--
ALTER TABLE `tags`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `taxables`
--
ALTER TABLE `taxables`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `taxes`
--
ALTER TABLE `taxes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `tax_additional_setups`
--
ALTER TABLE `tax_additional_setups`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `tenant_domain_configs`
--
ALTER TABLE `tenant_domain_configs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `translations`
--
ALTER TABLE `translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `v2_sidebar_pins`
--
ALTER TABLE `v2_sidebar_pins`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `vendor_cash_collections`
--
ALTER TABLE `vendor_cash_collections`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `vendor_commission_due_payments`
--
ALTER TABLE `vendor_commission_due_payments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `vendor_registration_reasons`
--
ALTER TABLE `vendor_registration_reasons`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `vendor_tax_reports`
--
ALTER TABLE `vendor_tax_reports`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `vendor_withdraw_method_infos`
--
ALTER TABLE `vendor_withdraw_method_infos`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `wishlists`
--
ALTER TABLE `wishlists`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `withdrawal_methods`
--
ALTER TABLE `withdrawal_methods`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `withdraw_requests`
--
ALTER TABLE `withdraw_requests`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `ai_chat_messages`
--
ALTER TABLE `ai_chat_messages`
  ADD CONSTRAINT `ai_chat_messages_session_id_foreign` FOREIGN KEY (`session_id`) REFERENCES `ai_chat_sessions` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `campaign_shops`
--
ALTER TABLE `campaign_shops`
  ADD CONSTRAINT `campaign_shops_campaign_id_foreign` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `campaign_shop_products`
--
ALTER TABLE `campaign_shop_products`
  ADD CONSTRAINT `campaign_shop_products_campaign_shop_id_foreign` FOREIGN KEY (`campaign_shop_id`) REFERENCES `campaign_shops` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `campaign_shop_products_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `courier_tracking_events`
--
ALTER TABLE `courier_tracking_events`
  ADD CONSTRAINT `courier_tracking_events_courier_shipment_id_foreign` FOREIGN KEY (`courier_shipment_id`) REFERENCES `courier_shipments` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `erp_webhook_deliveries`
--
ALTER TABLE `erp_webhook_deliveries`
  ADD CONSTRAINT `erp_webhook_deliveries_erp_api_token_id_foreign` FOREIGN KEY (`erp_api_token_id`) REFERENCES `erp_api_tokens` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `ledger_accounts`
--
ALTER TABLE `ledger_accounts`
  ADD CONSTRAINT `ledger_accounts_parent_foreign` FOREIGN KEY (`parent_id`) REFERENCES `ledger_accounts` (`id`);

--
-- Constraints for table `ledger_balances`
--
ALTER TABLE `ledger_balances`
  ADD CONSTRAINT `ledger_balances_account_foreign` FOREIGN KEY (`account_id`) REFERENCES `ledger_accounts` (`id`);

--
-- Constraints for table `ledger_entries`
--
ALTER TABLE `ledger_entries`
  ADD CONSTRAINT `ledger_entries_account_foreign` FOREIGN KEY (`account_id`) REFERENCES `ledger_accounts` (`id`),
  ADD CONSTRAINT `ledger_entries_journal_foreign` FOREIGN KEY (`journal_id`) REFERENCES `ledger_journals` (`id`);

--
-- Constraints for table `ledger_journals`
--
ALTER TABLE `ledger_journals`
  ADD CONSTRAINT `ledger_journals_reversal_foreign` FOREIGN KEY (`reversal_of_id`) REFERENCES `ledger_journals` (`id`);

--
-- Constraints for table `ledger_periods`
--
ALTER TABLE `ledger_periods`
  ADD CONSTRAINT `ledger_periods_journal_foreign` FOREIGN KEY (`closing_journal_id`) REFERENCES `ledger_journals` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `products_retail`
--
ALTER TABLE `products_retail`
  ADD CONSTRAINT `products_retail_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `products_wholesale`
--
ALTER TABLE `products_wholesale`
  ADD CONSTRAINT `products_wholesale_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `products_wholesale_attribute_images`
--
ALTER TABLE `products_wholesale_attribute_images`
  ADD CONSTRAINT `products_wholesale_attribute_images_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `product_faqs`
--
ALTER TABLE `product_faqs`
  ADD CONSTRAINT `product_faqs_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `product_seos`
--
ALTER TABLE `product_seos`
  ADD CONSTRAINT `product_seos_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `product_stocks`
--
ALTER TABLE `product_stocks`
  ADD CONSTRAINT `product_stocks_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `reviews`
--
ALTER TABLE `reviews`
  ADD CONSTRAINT `reviews_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
