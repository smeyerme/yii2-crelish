<?php
namespace giantbits\crelish\migrations;

use yii\db\Migration;

/**
 * One-time links to set a CMS password (CrelishPasswordLink): "Forgot password?" on the
 * login page and invitation links copied from the user form. Only a SHA-256 fingerprint
 * of each link is stored. Skips the table if it exists.
 */
class m261207_120000_create_password_link_table extends Migration
{
  private const TABLE = '{{%crelish_password_link}}';

  public function safeUp()
  {
    if ($this->db->getTableSchema(self::TABLE, true) !== null) {
      return;
    }

    $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
    $this->createTable(self::TABLE, [
      'id' => $this->primaryKey(),
      'token_hash' => $this->char(64)->notNull(),
      'user_uuid' => $this->string(36)->notNull(),
      'purpose' => $this->string(16)->notNull(),
      'created_at' => $this->integer()->notNull(),
      'expires_at' => $this->integer()->notNull(),
      'used_at' => $this->integer()->null(),
      'created_by' => $this->string(36)->null(),
      'created_ip' => $this->string(45)->null(),
    ], $options);
    $this->createIndex('idx_crelish_password_link_token', self::TABLE, 'token_hash', true);
    $this->createIndex('idx_crelish_password_link_user', self::TABLE, ['user_uuid', 'created_at']);
    $this->createIndex('idx_crelish_password_link_ip', self::TABLE, ['created_ip', 'created_at']);
  }

  public function safeDown()
  {
    $this->dropTable(self::TABLE);
  }
}
