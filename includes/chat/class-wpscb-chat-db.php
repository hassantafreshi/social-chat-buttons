<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Custom tables for live chat. Conversations and messages do not belong in wp_options.
 */
class WPSCB_Chat_DB {

    const DB_VERSION = '1';

    public static function table( $name ) {
        global $wpdb;
        return $wpdb->prefix . 'wpscb_' . $name;
    }

    public static function install() {
        global $wpdb;
        if ( get_option( 'wpscb_db_version' ) === self::DB_VERSION && self::tables_exist() ) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $conv    = self::table( 'conversations' );
        $msg     = self::table( 'messages' );
        $agents  = self::table( 'agents' );

        // dbDelta is picky: two spaces after PRIMARY KEY, one field per line.
        dbDelta( "CREATE TABLE {$conv} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  visitor_hash char(64) NOT NULL,
  visitor_name varchar(120) NOT NULL DEFAULT '',
  visitor_email varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'open',
  assigned_agent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  tg_thread_id bigint(20) NOT NULL DEFAULT 0,
  tg_root_message_id bigint(20) NOT NULL DEFAULT 0,
  page_url varchar(2048) NOT NULL DEFAULT '',
  locale varchar(20) NOT NULL DEFAULT '',
  consent_at datetime NULL DEFAULT NULL,
  ip_hash varchar(64) NOT NULL DEFAULT '',
  unread_admin int(10) unsigned NOT NULL DEFAULT 0,
  timeout_notified tinyint(1) NOT NULL DEFAULT 0,
  last_visitor_at datetime NULL DEFAULT NULL,
  last_agent_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY visitor_hash (visitor_hash),
  KEY status_updated (status,updated_at),
  KEY tg_thread_id (tg_thread_id),
  KEY visitor_email (visitor_email)
) {$charset};" );

        dbDelta( "CREATE TABLE {$msg} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  conversation_id bigint(20) unsigned NOT NULL,
  sender varchar(10) NOT NULL,
  agent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  author varchar(120) NOT NULL DEFAULT '',
  body text NOT NULL,
  channel varchar(20) NOT NULL DEFAULT 'web',
  external_id varchar(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY conversation_id (conversation_id,id),
  KEY external_id (external_id)
) {$charset};" );

        dbDelta( "CREATE TABLE {$agents} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  photo_id bigint(20) unsigned NOT NULL DEFAULT 0,
  wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  telegram_user_id bigint(20) NOT NULL DEFAULT 0,
  telegram_username varchar(64) NOT NULL DEFAULT '',
  timezone varchar(64) NOT NULL DEFAULT '',
  schedule longtext NULL,
  exceptions longtext NULL,
  departments text NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  paused tinyint(1) NOT NULL DEFAULT 0,
  sort int(11) NOT NULL DEFAULT 0,
  rr_last_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY telegram_user_id (telegram_user_id)
) {$charset};" );

        update_option( 'wpscb_db_version', self::DB_VERSION );
    }

    public static function tables_exist() {
        global $wpdb;
        $t = self::table( 'agents' );
        return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    public static function now() {
        return gmdate( 'Y-m-d H:i:s' );
    }

    /** MySQL UTC datetime → ISO-8601 (or null). */
    public static function iso( $mysql ) {
        if ( empty( $mysql ) || '0000-00-00 00:00:00' === $mysql ) {
            return null;
        }
        return str_replace( ' ', 'T', $mysql ) . 'Z';
    }
}
