-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 09, 2026 at 06:00 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";

--
-- Database: `bhoomitraa`
--

-- --------------------------------------------------------

--
-- Table structure for table `fertilizers`
--

CREATE TABLE `fertilizers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `slug` varchar(220) NOT NULL,
  `fertilizer_code` varchar(100) DEFAULT NULL,
  `fertilizer_type` varchar(40) NOT NULL,
  `form` varchar(30) NOT NULL,
  `brand_name` varchar(150) DEFAULT NULL,
  `manufacturer_name` varchar(200) DEFAULT NULL,
  `grade` varchar(50) DEFAULT NULL,
  `default_unit_code` varchar(20) NOT NULL,
  `reference_pack_quantity` decimal(14,4) DEFAULT NULL,
  `reference_pack_unit_code` varchar(20) DEFAULT NULL,
  `application_method` varchar(40) DEFAULT NULL,
  `composition_notes` text DEFAULT NULL,
  `source_id` bigint(20) UNSIGNED DEFAULT NULL,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `requested_is_active` tinyint(1) NOT NULL DEFAULT 0,
  `setup_status` varchar(20) NOT NULL DEFAULT 'draft',
  `completed_step` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_images`
--

CREATE TABLE `fertilizer_images` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `fertilizer_id` bigint(20) UNSIGNED NOT NULL,
  `image_path` varchar(500) NOT NULL,
  `alt_text` varchar(255) DEFAULT NULL,
  `sort_order` int(10) UNSIGNED NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_nutrients`
--

CREATE TABLE `fertilizer_nutrients` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `fertilizer_id` bigint(20) UNSIGNED NOT NULL,
  `nutrient_code` varchar(20) NOT NULL,
  `content_value` decimal(12,4) NOT NULL,
  `content_unit_code` varchar(20) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_recommendations`
--

CREATE TABLE `fertilizer_recommendations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `crop_id` bigint(20) UNSIGNED NOT NULL,
  `variety_scope` varchar(20) NOT NULL DEFAULT 'all',
  `season_scope` varchar(20) NOT NULL DEFAULT 'all',
  `irrigation_condition` varchar(30) DEFAULT NULL,
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `region_scope` varchar(20) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_recommendation_nutrients`
--

CREATE TABLE `fertilizer_recommendation_nutrients` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `fertilizer_recommendation_id` bigint(20) UNSIGNED NOT NULL,
  `nutrient_code` varchar(20) NOT NULL,
  `soil_status` varchar(30) NOT NULL DEFAULT 'general',
  `soil_test_standard_code` varchar(100) DEFAULT NULL,
  `recommended_quantity` decimal(14,4) NOT NULL,
  `unit_code` varchar(20) NOT NULL,
  `area_unit_code` varchar(20) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_recommendation_regions`
--

CREATE TABLE `fertilizer_recommendation_regions` (
  `fertilizer_recommendation_id` bigint(20) UNSIGNED NOT NULL,
  `region_id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_recommendation_seasons`
--

CREATE TABLE `fertilizer_recommendation_seasons` (
  `fertilizer_recommendation_id` bigint(20) UNSIGNED NOT NULL,
  `season_id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_recommendation_varieties`
--

CREATE TABLE `fertilizer_recommendation_varieties` (
  `fertilizer_recommendation_id` bigint(20) UNSIGNED NOT NULL,
  `crop_variety_id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fertilizer_translations`
--

CREATE TABLE `fertilizer_translations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `fertilizer_id` bigint(20) UNSIGNED NOT NULL,
  `locale` varchar(12) NOT NULL,
  `name` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `usage_instructions` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_assessment_types`
--

CREATE TABLE `soil_assessment_types` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `assessment_type` varchar(40) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `image` varchar(500) DEFAULT NULL,
  `sort_order` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_assessment_type_translations`
--

CREATE TABLE `soil_assessment_type_translations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `soil_assessment_type_id` bigint(20) UNSIGNED NOT NULL,
  `locale` varchar(10) NOT NULL,
  `title` varchar(150) NOT NULL,
  `short_description` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_problems`
--

CREATE TABLE `soil_problems` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `slug` varchar(150) NOT NULL,
  `problem_type` varchar(30) NOT NULL,
  `image` varchar(500) DEFAULT NULL,
  `default_priority` varchar(20) NOT NULL DEFAULT 'medium',
  `sort_order` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_problem_rules`
--

CREATE TABLE `soil_problem_rules` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `soil_problem_id` bigint(20) UNSIGNED NOT NULL,
  `input_type` varchar(20) NOT NULL,
  `conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`conditions`)),
  `evidence_status` varchar(30) NOT NULL DEFAULT 'suspected',
  `source_id` bigint(20) UNSIGNED DEFAULT NULL,
  `source_reference` varchar(500) DEFAULT NULL,
  `version` smallint(5) UNSIGNED NOT NULL DEFAULT 1,
  `previous_rule_id` bigint(20) UNSIGNED DEFAULT NULL,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_problem_translations`
--

CREATE TABLE `soil_problem_translations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `soil_problem_id` bigint(20) UNSIGNED NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `short_description` varchar(500) DEFAULT NULL,
  `description` text NOT NULL,
  `possible_causes` text DEFAULT NULL,
  `crop_impact` text DEFAULT NULL,
  `identification_signs` text DEFAULT NULL,
  `confirmation_guidance` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_problem_treatments`
--

CREATE TABLE `soil_problem_treatments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `soil_problem_id` bigint(20) UNSIGNED NOT NULL,
  `soil_treatment_id` bigint(20) UNSIGNED NOT NULL,
  `recommendation_type` varchar(20) NOT NULL DEFAULT 'supportive',
  `allowed_evidence` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`allowed_evidence`)),
  `applicability_conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`applicability_conditions`)),
  `sort_order` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_treatments`
--

CREATE TABLE `soil_treatments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `slug` varchar(150) NOT NULL,
  `treatment_type` varchar(30) NOT NULL,
  `application_timing` varchar(30) NOT NULL DEFAULT 'condition_based',
  `application_days` smallint(5) UNSIGNED DEFAULT NULL,
  `requires_soil_test` tinyint(1) NOT NULL DEFAULT 0,
  `requires_expert_review` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `requested_is_active` tinyint(1) NOT NULL DEFAULT 0,
  `setup_status` varchar(20) NOT NULL DEFAULT 'draft',
  `completed_step` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ;

-- --------------------------------------------------------

--
-- Table structure for table `soil_treatment_fertilizers`
--

CREATE TABLE `soil_treatment_fertilizers` (
  `soil_treatment_id` bigint(20) UNSIGNED NOT NULL,
  `fertilizer_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_treatment_images`
--

CREATE TABLE `soil_treatment_images` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `soil_treatment_id` bigint(20) UNSIGNED NOT NULL,
  `image` varchar(500) NOT NULL,
  `sort_order` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soil_treatment_translations`
--

CREATE TABLE `soil_treatment_translations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `soil_treatment_id` bigint(20) UNSIGNED NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `short_description` varchar(500) DEFAULT NULL,
  `description` text NOT NULL,
  `benefits` text DEFAULT NULL,
  `application_guidance` text DEFAULT NULL,
  `precautions` text DEFAULT NULL,
  `expected_improvement` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `fertilizers`
--
ALTER TABLE `fertilizers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `fertilizers_slug_unique` (`slug`),
  ADD UNIQUE KEY `fertilizers_fertilizer_code_unique` (`fertilizer_code`),
  ADD KEY `fertilizers_setup_status_is_active_index` (`setup_status`,`is_active`),
  ADD KEY `fertilizers_fertilizer_type_form_index` (`fertilizer_type`,`form`),
  ADD KEY `fertilizers_verification_status_index` (`verification_status`),
  ADD KEY `fertilizers_source_id_foreign` (`source_id`);

--
-- Indexes for table `fertilizer_images`
--
ALTER TABLE `fertilizer_images`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fertilizer_images_fertilizer_id_sort_order_index` (`fertilizer_id`,`sort_order`);

--
-- Indexes for table `fertilizer_nutrients`
--
ALTER TABLE `fertilizer_nutrients`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_fertilizer_nutrient_unit` (`fertilizer_id`,`nutrient_code`,`content_unit_code`);

--
-- Indexes for table `fertilizer_recommendations`
--
ALTER TABLE `fertilizer_recommendations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fertilizer_recommendations_region_scope_index` (`region_scope`),
  ADD KEY `idx_fert_rec_crop_active` (`crop_id`,`is_active`);

--
-- Indexes for table `fertilizer_recommendation_nutrients`
--
ALTER TABLE `fertilizer_recommendation_nutrients`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_fert_rec_nutrient_status` (`fertilizer_recommendation_id`,`nutrient_code`,`soil_status`);

--
-- Indexes for table `fertilizer_recommendation_regions`
--
ALTER TABLE `fertilizer_recommendation_regions`
  ADD PRIMARY KEY (`fertilizer_recommendation_id`,`region_id`),
  ADD KEY `fertilizer_recommendation_regions_region_id_foreign` (`region_id`);

--
-- Indexes for table `fertilizer_recommendation_seasons`
--
ALTER TABLE `fertilizer_recommendation_seasons`
  ADD PRIMARY KEY (`fertilizer_recommendation_id`,`season_id`),
  ADD KEY `idx_fert_rec_seasons_master` (`season_id`);

--
-- Indexes for table `fertilizer_recommendation_varieties`
--
ALTER TABLE `fertilizer_recommendation_varieties`
  ADD PRIMARY KEY (`fertilizer_recommendation_id`,`crop_variety_id`),
  ADD KEY `idx_fert_rec_varieties_master` (`crop_variety_id`);

--
-- Indexes for table `fertilizer_translations`
--
ALTER TABLE `fertilizer_translations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `fertilizer_translations_fertilizer_id_locale_unique` (`fertilizer_id`,`locale`),
  ADD KEY `fertilizer_translations_locale_name_index` (`locale`,`name`);

--
-- Indexes for table `soil_assessment_types`
--
ALTER TABLE `soil_assessment_types`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_soil_assessment_types_slug` (`assessment_type`,`slug`),
  ADD KEY `idx_soil_assessment_types_options` (`assessment_type`,`status`,`sort_order`,`id`);

--
-- Indexes for table `soil_assessment_type_translations`
--
ALTER TABLE `soil_assessment_type_translations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_soil_assessment_type_locale` (`soil_assessment_type_id`,`locale`);

--
-- Indexes for table `soil_problems`
--
ALTER TABLE `soil_problems`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `soil_problems_slug_unique` (`slug`),
  ADD KEY `soil_problems_problem_type_is_active_sort_order_index` (`problem_type`,`is_active`,`sort_order`);

--
-- Indexes for table `soil_problem_rules`
--
ALTER TABLE `soil_problem_rules`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `soil_problem_rules_previous_rule_id_unique` (`previous_rule_id`),
  ADD KEY `soil_problem_rules_source_id_foreign` (`source_id`),
  ADD KEY `idx_soil_problem_rules_problem` (`soil_problem_id`,`is_active`),
  ADD KEY `idx_soil_problem_rules_publication` (`input_type`,`verification_status`,`is_active`);

--
-- Indexes for table `soil_problem_translations`
--
ALTER TABLE `soil_problem_translations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `soil_problem_translations_soil_problem_id_locale_unique` (`soil_problem_id`,`locale`);

--
-- Indexes for table `soil_problem_treatments`
--
ALTER TABLE `soil_problem_treatments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_soil_problem_treatment` (`soil_problem_id`,`soil_treatment_id`),
  ADD KEY `idx_soil_problem_treatment_problem` (`soil_problem_id`,`is_active`,`sort_order`),
  ADD KEY `idx_soil_problem_treatment_treatment` (`soil_treatment_id`,`is_active`);

--
-- Indexes for table `soil_treatments`
--
ALTER TABLE `soil_treatments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `soil_treatments_slug_unique` (`slug`),
  ADD KEY `soil_treatments_treatment_type_is_active_sort_order_index` (`treatment_type`,`is_active`,`sort_order`),
  ADD KEY `soil_treatments_setup_status_is_active_index` (`setup_status`,`is_active`),
  ADD KEY `soil_treatments_verification_status_index` (`verification_status`);

--
-- Indexes for table `soil_treatment_fertilizers`
--
ALTER TABLE `soil_treatment_fertilizers`
  ADD PRIMARY KEY (`soil_treatment_id`,`fertilizer_id`),
  ADD KEY `soil_treatment_fertilizers_fertilizer_id_index` (`fertilizer_id`);

--
-- Indexes for table `soil_treatment_images`
--
ALTER TABLE `soil_treatment_images`
  ADD PRIMARY KEY (`id`),
  ADD KEY `soil_treatment_images_soil_treatment_id_sort_order_index` (`soil_treatment_id`,`sort_order`);

--
-- Indexes for table `soil_treatment_translations`
--
ALTER TABLE `soil_treatment_translations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `soil_treatment_translations_soil_treatment_id_locale_unique` (`soil_treatment_id`,`locale`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `fertilizers`
--
ALTER TABLE `fertilizers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fertilizer_images`
--
ALTER TABLE `fertilizer_images`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fertilizer_nutrients`
--
ALTER TABLE `fertilizer_nutrients`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fertilizer_recommendations`
--
ALTER TABLE `fertilizer_recommendations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fertilizer_recommendation_nutrients`
--
ALTER TABLE `fertilizer_recommendation_nutrients`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fertilizer_translations`
--
ALTER TABLE `fertilizer_translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_assessment_types`
--
ALTER TABLE `soil_assessment_types`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_assessment_type_translations`
--
ALTER TABLE `soil_assessment_type_translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_problems`
--
ALTER TABLE `soil_problems`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_problem_rules`
--
ALTER TABLE `soil_problem_rules`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_problem_translations`
--
ALTER TABLE `soil_problem_translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_problem_treatments`
--
ALTER TABLE `soil_problem_treatments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_treatments`
--
ALTER TABLE `soil_treatments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_treatment_images`
--
ALTER TABLE `soil_treatment_images`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `soil_treatment_translations`
--
ALTER TABLE `soil_treatment_translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `fertilizers`
--
ALTER TABLE `fertilizers`
  ADD CONSTRAINT `fertilizers_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `fertilizer_images`
--
ALTER TABLE `fertilizer_images`
  ADD CONSTRAINT `fertilizer_images_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fertilizer_nutrients`
--
ALTER TABLE `fertilizer_nutrients`
  ADD CONSTRAINT `fertilizer_nutrients_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fertilizer_recommendations`
--
ALTER TABLE `fertilizer_recommendations`
  ADD CONSTRAINT `fertilizer_recommendations_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`);

--
-- Constraints for table `fertilizer_recommendation_nutrients`
--
ALTER TABLE `fertilizer_recommendation_nutrients`
  ADD CONSTRAINT `fk_fert_rec_nutrients_parent` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fertilizer_recommendation_regions`
--
ALTER TABLE `fertilizer_recommendation_regions`
  ADD CONSTRAINT `fertilizer_recommendation_regions_region_id_foreign` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`),
  ADD CONSTRAINT `fk_fert_rec_regions_parent` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fertilizer_recommendation_seasons`
--
ALTER TABLE `fertilizer_recommendation_seasons`
  ADD CONSTRAINT `fk_fert_rec_seasons_master` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`),
  ADD CONSTRAINT `fk_fert_rec_seasons_parent` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fertilizer_recommendation_varieties`
--
ALTER TABLE `fertilizer_recommendation_varieties`
  ADD CONSTRAINT `fk_fert_rec_varieties_master` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`),
  ADD CONSTRAINT `fk_fert_rec_varieties_parent` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fertilizer_translations`
--
ALTER TABLE `fertilizer_translations`
  ADD CONSTRAINT `fertilizer_translations_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `soil_assessment_type_translations`
--
ALTER TABLE `soil_assessment_type_translations`
  ADD CONSTRAINT `fk_soil_type_translation` FOREIGN KEY (`soil_assessment_type_id`) REFERENCES `soil_assessment_types` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `soil_problem_rules`
--
ALTER TABLE `soil_problem_rules`
  ADD CONSTRAINT `soil_problem_rules_previous_rule_id_foreign` FOREIGN KEY (`previous_rule_id`) REFERENCES `soil_problem_rules` (`id`),
  ADD CONSTRAINT `soil_problem_rules_soil_problem_id_foreign` FOREIGN KEY (`soil_problem_id`) REFERENCES `soil_problems` (`id`),
  ADD CONSTRAINT `soil_problem_rules_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`);

--
-- Constraints for table `soil_problem_translations`
--
ALTER TABLE `soil_problem_translations`
  ADD CONSTRAINT `soil_problem_translations_soil_problem_id_foreign` FOREIGN KEY (`soil_problem_id`) REFERENCES `soil_problems` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `soil_problem_treatments`
--
ALTER TABLE `soil_problem_treatments`
  ADD CONSTRAINT `soil_problem_treatments_soil_problem_id_foreign` FOREIGN KEY (`soil_problem_id`) REFERENCES `soil_problems` (`id`),
  ADD CONSTRAINT `soil_problem_treatments_soil_treatment_id_foreign` FOREIGN KEY (`soil_treatment_id`) REFERENCES `soil_treatments` (`id`);

--
-- Constraints for table `soil_treatment_fertilizers`
--
ALTER TABLE `soil_treatment_fertilizers`
  ADD CONSTRAINT `soil_treatment_fertilizers_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`),
  ADD CONSTRAINT `soil_treatment_fertilizers_soil_treatment_id_foreign` FOREIGN KEY (`soil_treatment_id`) REFERENCES `soil_treatments` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `soil_treatment_images`
--
ALTER TABLE `soil_treatment_images`
  ADD CONSTRAINT `soil_treatment_images_soil_treatment_id_foreign` FOREIGN KEY (`soil_treatment_id`) REFERENCES `soil_treatments` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `soil_treatment_translations`
--
ALTER TABLE `soil_treatment_translations`
  ADD CONSTRAINT `soil_treatment_translations_soil_treatment_id_foreign` FOREIGN KEY (`soil_treatment_id`) REFERENCES `soil_treatments` (`id`) ON DELETE CASCADE;
COMMIT;
