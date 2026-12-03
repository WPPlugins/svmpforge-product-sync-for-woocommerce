<?php
/**
 * Table definitions.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Db;

use Svmpforge\ProductSync\Db\Schema;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class SchemaTest extends TestCase {

	public function test_table_sets_per_role(): void {
		$all = Schema::tablesFor( Role::HubNode );
		$this->assertCount( 24, $all );
		$this->assertSame( $all, Schema::tablesFor( Role::Unconfigured ) );
		$this->assertContains( 'svmp_sites', Schema::tablesFor( Role::Hub ) );
		$this->assertNotContains( 'svmp_outbox', Schema::tablesFor( Role::Hub ) );
		$this->assertContains( 'svmp_outbox', Schema::tablesFor( Role::Node ) );
		$this->assertNotContains( 'svmp_sites', Schema::tablesFor( Role::Node ) );
		foreach ( array( Role::Hub, Role::Node ) as $role ) {
			$this->assertContains( 'svmp_nonces', Schema::tablesFor( $role ) );
			$this->assertContains( 'svmp_node_log', Schema::tablesFor( $role ), 'Every role writes the local log.' );
		}
	}

	public function test_statements_follow_dbdelta_rules(): void {
		$statements = Schema::statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci', Role::HubNode );
		$this->assertCount( 24, $statements );

		foreach ( $statements as $sql ) {
			$this->assertMatchesRegularExpression( '/^CREATE TABLE wp_svmp_[a-z_]+ \(/', $sql );
			$this->assertStringContainsString( 'PRIMARY KEY  (', $sql, 'dbDelta needs two spaces after PRIMARY KEY.' );
			$this->assertStringNotContainsString( 'IF NOT EXISTS', $sql );
			$this->assertStringNotContainsString( '%1$s', $sql );
			$this->assertStringNotContainsString( '%2$s', $sql );
			$this->assertStringEndsWith( 'utf8mb4_unicode_520_ci', rtrim( $sql ) );
		}
	}
}
