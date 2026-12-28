<?php
/**
 * The tables a new installation of 1.2.3 creates, as MariaDB reports them.
 *
 * @return array<string, string>
 */

return array(
    'ct_tours' => <<<'SQL'
CREATE TABLE `{prefix}ct_tours` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `year` varchar(4) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `custom_fields` text DEFAULT NULL,
  `bp_integration` tinyint(1) DEFAULT 0,
  `bp_activity_enabled` tinyint(1) DEFAULT 1,
  `bp_activity_main_feed_override` tinyint(1) DEFAULT 0,
  `bp_group_id` mediumint(9) DEFAULT NULL,
  `visibility` varchar(50) DEFAULT 'public',
  `allowed_editors` varchar(255) DEFAULT '',
  `allowed_participants` varchar(255) DEFAULT '',
  `participant_mode` varchar(50) DEFAULT 'select_users',
  `interaction_mode` varchar(50) DEFAULT 'participants_only',
  `share_token` varchar(64) DEFAULT '',
  `token_links_enabled` tinyint(1) DEFAULT 1,
  `token_link_generation_scope` varchar(50) DEFAULT 'admins',
  `timezone` varchar(100) DEFAULT 'UTC',
  `focus_current_stop_default` tinyint(1) DEFAULT 0,
  `map_tile_url` varchar(1024) DEFAULT NULL,
  `map_provider_config` longtext DEFAULT NULL,
  `stadia_api_key` varchar(255) DEFAULT NULL,
  `google_maps_api_key` varchar(255) DEFAULT NULL,
  `map_hide_labels` tinyint(1) DEFAULT 0,
  `loading_bg_url` varchar(1024) DEFAULT NULL,
  `loading_icon_url` varchar(1024) DEFAULT '',
  `disable_loading_screen` tinyint(1) DEFAULT 0,
  `loading_min_time` int(11) DEFAULT 1500,
  `enabled_views` varchar(255) DEFAULT 'timeline,stories,map-only',
  `default_view` varchar(50) DEFAULT 'timeline',
  `mobile_default_view` varchar(50) DEFAULT 'map-only',
  `default_items_view` varchar(50) DEFAULT 'all',
  `available_map_layers` varchar(1024) DEFAULT '',
  `ack_enable` tinyint(1) DEFAULT 0,
  `ack_title` varchar(255) DEFAULT 'Please Note',
  `ack_message` text DEFAULT NULL,
  `ack_button_text` varchar(50) DEFAULT 'I Understand',
  `show_connecting_lines` tinyint(1) DEFAULT 1,
  `group_proximate_stops` tinyint(1) DEFAULT 1,
  `map_blur_effect` tinyint(1) DEFAULT 0,
  `pin_style` varchar(50) DEFAULT 'circle',
  `stop_type_labels` text DEFAULT NULL,
  `documents` text DEFAULT NULL,
  `content_sections` text DEFAULT NULL,
  `route_mode` varchar(50) DEFAULT 'straight',
  `route_geometry` longtext DEFAULT NULL,
  `route_distance` decimal(10,2) DEFAULT 0.00,
  `route_legs` longtext DEFAULT NULL,
  `map_annotations` longtext DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_tour_days' => <<<'SQL'
CREATE TABLE `{prefix}ct_tour_days` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `tour_id` mediumint(9) NOT NULL,
  `day_number` int(11) NOT NULL,
  `date_string` varchar(100) DEFAULT NULL,
  `actual_date` date DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `image_url` varchar(1024) DEFAULT NULL,
  `bg_color` varchar(50) DEFAULT 'bg-blue-500',
  `text_color` varchar(50) DEFAULT 'text-blue-500',
  PRIMARY KEY (`id`),
  KEY `fk_ct_tour_days_tour_id` (`tour_id`),
  CONSTRAINT `fk_ct_tour_days_tour_id` FOREIGN KEY (`tour_id`) REFERENCES `{prefix}ct_tours` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_tour_stops' => <<<'SQL'
CREATE TABLE `{prefix}ct_tour_stops` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `tour_id` mediumint(9) NOT NULL,
  `day_id` mediumint(9) NOT NULL DEFAULT 0,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `start_time` varchar(10) DEFAULT '',
  `end_time` varchar(10) DEFAULT '',
  `time_string` varchar(100) DEFAULT NULL,
  `step_number` int(11) NOT NULL,
  `tour_date` varchar(100) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `location_name` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,6) DEFAULT NULL,
  `longitude` decimal(10,6) DEFAULT NULL,
  `bg_color` varchar(50) DEFAULT 'bg-blue-500',
  `text_color` varchar(50) DEFAULT 'text-blue-500',
  `stop_type` varchar(50) DEFAULT 'attraction',
  `transit_to_next` text DEFAULT NULL,
  `custom_data` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `image_url` varchar(1024) DEFAULT NULL,
  `media` text DEFAULT NULL,
  `gmaps_link` varchar(1024) DEFAULT NULL,
  `wiki_link` varchar(1024) DEFAULT NULL,
  `website_link` varchar(1024) DEFAULT NULL,
  `documents` text DEFAULT NULL,
  `content_sections` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_ct_tour_stops_tour_id` (`tour_id`),
  KEY `fk_ct_tour_stops_day_id` (`day_id`),
  CONSTRAINT `fk_ct_tour_stops_day_id` FOREIGN KEY (`day_id`) REFERENCES `{prefix}ct_tour_days` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ct_tour_stops_tour_id` FOREIGN KEY (`tour_id`) REFERENCES `{prefix}ct_tours` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_docs' => <<<'SQL'
CREATE TABLE `{prefix}ct_docs` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `scope` varchar(20) NOT NULL DEFAULT 'global',
  `tour_id` mediumint(9) NOT NULL DEFAULT 0,
  `markdown` longtext DEFAULT NULL,
  `updated_by` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `scope_tour` (`scope`,`tour_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_docs_media' => <<<'SQL'
CREATE TABLE `{prefix}ct_docs_media` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `scope` varchar(20) NOT NULL DEFAULT 'global',
  `tour_id` mediumint(9) NOT NULL DEFAULT 0,
  `placeholder_id` varchar(191) NOT NULL,
  `file_name` varchar(255) DEFAULT '',
  `file_url` varchar(1024) DEFAULT '',
  `storage_key` varchar(1024) DEFAULT '',
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `mime_type` varchar(100) DEFAULT '',
  `alt_text` varchar(255) DEFAULT '',
  `caption` text DEFAULT NULL,
  `poster_url` varchar(1024) DEFAULT '',
  `annotations` longtext DEFAULT NULL,
  `derivative_status` varchar(20) DEFAULT '',
  `derivative_error` text DEFAULT NULL,
  `derivative_registry` longtext DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `scope_tour_placeholder` (`scope`,`tour_id`,`placeholder_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_media' => <<<'SQL'
CREATE TABLE `{prefix}ct_media` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `tour_id` mediumint(9) NOT NULL DEFAULT 0,
  `file_name` varchar(255) NOT NULL,
  `file_url` varchar(1024) NOT NULL,
  `mime_type` varchar(50) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `source` varchar(50) DEFAULT 'local',
  `attribution` text DEFAULT NULL,
  `metadata` longtext DEFAULT NULL,
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `is_protected` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `media_user` (`user_id`),
  KEY `media_tour` (`tour_id`),
  CONSTRAINT `fk_ct_media_tour_id` FOREIGN KEY (`tour_id`) REFERENCES `{prefix}ct_tours` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_new_story_email_batches' => <<<'SQL'
CREATE TABLE `{prefix}ct_new_story_email_batches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `recipient_id` bigint(20) unsigned NOT NULL,
  `tour_id` mediumint(9) NOT NULL,
  `story_ids` longtext NOT NULL,
  `send_after` datetime NOT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `recipient_tour_pending` (`recipient_id`,`tour_id`,`sent_at`),
  KEY `send_after` (`send_after`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_push_subscriptions' => <<<'SQL'
CREATE TABLE `{prefix}ct_push_subscriptions` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `endpoint` text NOT NULL,
  `keys_p256dh` varchar(255) NOT NULL,
  `keys_auth` varchar(255) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_rate_limits' => <<<'SQL'
CREATE TABLE `{prefix}ct_rate_limits` (
  `rate_key` char(64) NOT NULL,
  `request_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `window_end` bigint(20) unsigned NOT NULL,
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`rate_key`),
  KEY `window_end` (`window_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_route_legs' => <<<'SQL'
CREATE TABLE `{prefix}ct_route_legs` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `tour_id` mediumint(9) NOT NULL,
  `origin_stop_id` mediumint(9) NOT NULL,
  `destination_stop_id` mediumint(9) NOT NULL,
  `mode` varchar(50) DEFAULT 'straight',
  `distance` decimal(10,2) DEFAULT 0.00,
  `geometry` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `origin_dest` (`origin_stop_id`,`destination_stop_id`),
  KEY `tour_id` (`tour_id`),
  KEY `fk_ct_route_legs_dest` (`destination_stop_id`),
  CONSTRAINT `fk_ct_route_legs_dest` FOREIGN KEY (`destination_stop_id`) REFERENCES `{prefix}ct_tour_stops` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ct_route_legs_orig` FOREIGN KEY (`origin_stop_id`) REFERENCES `{prefix}ct_tour_stops` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_stories' => <<<'SQL'
CREATE TABLE `{prefix}ct_stories` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `tour_id` mediumint(9) NOT NULL DEFAULT 0,
  `stop_id` mediumint(9) NOT NULL DEFAULT 0,
  `parent_id` mediumint(9) NOT NULL DEFAULT 0,
  `user_id` bigint(20) unsigned NOT NULL,
  `content` text NOT NULL,
  `photo_url` varchar(1024) DEFAULT NULL,
  `media` text DEFAULT NULL,
  `visibility` varchar(50) DEFAULT 'tour',
  `lat` decimal(10,6) DEFAULT NULL,
  `lng` decimal(10,6) DEFAULT NULL,
  `rating` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `tour_created` (`tour_id`,`created_at`,`id`),
  KEY `stop_created` (`stop_id`,`created_at`,`id`),
  KEY `parent_created` (`parent_id`,`created_at`,`id`),
  CONSTRAINT `fk_ct_stories_tour_id` FOREIGN KEY (`tour_id`) REFERENCES `{prefix}ct_tours` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_story_batch_drafts' => <<<'SQL'
CREATE TABLE `{prefix}ct_story_batch_drafts` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `tour_id` mediumint(9) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `title` varchar(255) DEFAULT '',
  `state` longtext DEFAULT NULL,
  `media_ids` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `tour_user` (`tour_id`,`user_id`),
  KEY `updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_story_likes' => <<<'SQL'
CREATE TABLE `{prefix}ct_story_likes` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `story_id` mediumint(9) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `story_user` (`story_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_story_notification_jobs' => <<<'SQL'
CREATE TABLE `{prefix}ct_story_notification_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `story_id` mediumint(9) NOT NULL,
  `actor_id` bigint(20) unsigned NOT NULL,
  `recipient_ids` longtext NOT NULL,
  `cursor_position` int(10) unsigned NOT NULL DEFAULT 0,
  `available_at` datetime NOT NULL,
  `locked_until` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `story_job` (`story_id`),
  KEY `pending_jobs` (`completed_at`,`available_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_tour_bookmarks' => <<<'SQL'
CREATE TABLE `{prefix}ct_tour_bookmarks` (
  `id` mediumint(9) NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `tour_id` mediumint(9) NOT NULL,
  `stop_id` mediumint(9) DEFAULT NULL,
  `lat` decimal(10,6) DEFAULT NULL,
  `lng` decimal(10,6) DEFAULT NULL,
  `title` varchar(255) DEFAULT '',
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_upload_reservations' => <<<'SQL'
CREATE TABLE `{prefix}ct_upload_reservations` (
  `reservation_key` char(64) NOT NULL,
  `upload_id` varchar(64) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `tour_id` mediumint(9) unsigned NOT NULL DEFAULT 0,
  `file_name` varchar(255) NOT NULL,
  `expected_bytes` bigint(20) unsigned NOT NULL,
  `received_bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `expires_at` bigint(20) unsigned NOT NULL,
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`reservation_key`),
  KEY `reservation_user` (`user_id`,`expires_at`),
  KEY `reservation_tour` (`tour_id`,`expires_at`),
  KEY `reservation_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
    'ct_user_notification_settings' => <<<'SQL'
CREATE TABLE `{prefix}ct_user_notification_settings` (
  `user_id` bigint(20) unsigned NOT NULL,
  `notify_new_story` tinyint(1) DEFAULT 1,
  `notify_mentions` tinyint(1) DEFAULT 1,
  `notify_likes` tinyint(1) DEFAULT 1,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
SQL,
);
