<?php
/**
 * Facebook Pixel Plugin OptionFormFieldMappingStoreTest class.
 *
 * @package FacebookPixelPlugin
 */

/*
* Copyright (C) 2017-present, Meta, Inc.
*
* This program is free software; you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation; version 2 of the License.
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*/

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\Core\FormFieldMapper;
use FacebookPixelPlugin\Core\OptionFormFieldMappingStore;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * OptionFormFieldMappingStoreTest class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class OptionFormFieldMappingStoreTest extends FacebookWordpressTestBase {
    private const KEY = FacebookPluginConfig::FORM_FIELD_MAPPINGS_KEY;

    public function testReadUsesExistingOptionAndIgnoresCorruptValues() {
        $store = array( 'ninja-forms' => array( 1 => $this->entry( 'Contact' ) ) );
        $value = $store;
        \WP_Mock::userFunction(
            'get_option',
            array(
                'args'   => array( self::KEY, array() ),
                'return' => static function () use ( &$value ) {
                    return $value;
                },
            )
        );
        $backend = new OptionFormFieldMappingStore();

        $this->assertSame( $store, $backend->read() );
        $value = 'not-an-array';
        $this->assertSame( array(), $backend->read() );
    }

    public function testConcurrentSavesPreserveBothForms() {
        $db = $this->mock_database();
        $before = array( 'ninja-forms' => array( 1 => $this->entry( 'Original' ) ) );
        $winner = array( 'ninja-forms' => array( 1 => $this->entry( 'Saved by other request' ) ) );
        $entry = $this->entry( 'Saved by this request' );

        $this->expect_snapshots( $db, $this->row( $before ), $this->row( $winner ) );
        $this->expect_update( $db, $before, array( 'ninja-forms' => $before['ninja-forms'] + array( 2 => $entry ) ), 0 );
        $this->expect_update( $db, $winner, array( 'ninja-forms' => $winner['ninja-forms'] + array( 2 => $entry ) ), 1 );
        $this->expect_cache_invalidation();

        $this->assertTrue( ( new FormFieldMapper() )->save_form_mapping( 'ninja-forms', '2', 'Saved by this request', array( 'email' => 'email' ) ) );
    }

    public function testConcurrentFirstSaveDoesNotReplaceTheInsertedOption() {
        $db = $this->mock_database();
        $winner = array( 'contact-form-7' => array( 1 => $this->entry( 'Other form' ) ) );
        $this->expect_snapshots( $db, null, $this->row( $winner ) );
        $db->shouldReceive( 'prepare' )->once()->with(
            \Mockery::pattern( "/^INSERT INTO wp_options .*VALUES \(%s, %s, 'no'\) ON DUPLICATE KEY UPDATE option_id = option_id$/s" ),
            self::KEY,
            serialize( array() )
        )->andReturn( 'initialize option' );
        $db->shouldReceive( 'query' )->once()->with( 'initialize option' )->andReturn( 0 );
        $this->expect_update( $db, $winner, $winner + array( 'ninja-forms' => array( 1 => $this->entry( 'My form' ) ) ), 1 );
        $this->expect_cache_invalidation();

        $this->assertTrue( ( new FormFieldMapper() )->save_form_mapping( 'ninja-forms', '1', 'My form', array( 'email' => 'email' ) ) );
    }

    public function testClearingLegacyMappingPreservesConcurrentSaveAndClearsAutoloadCache() {
        $db = $this->mock_database();
        $before = array( 'contact-form-7' => array( 1 => $this->entry( 'Removed form' ) ) );
        $other = array( 'ninja-forms' => array( 2 => $this->entry( 'Added form' ) ) );
        $this->expect_snapshots( $db, $this->row( $before, 'yes' ), $this->row( $before + $other, 'yes' ) );
        $this->expect_update( $db, $before, array(), 0, 'yes' );
        $this->expect_update( $db, $before + $other, $other, 1, 'yes' );
        $this->expect_cache_invalidation( true );

        $this->assertTrue( ( new FormFieldMapper() )->delete_form_mapping( 'contact-form-7', '1' ) );
    }

    public function testSameMappingSucceedsWithoutWriting() {
        $db = $this->mock_database();
        $store = array( 'ninja-forms' => array( 1 => $this->entry( 'Contact' ) ) );
        $this->expect_snapshots( $db, $this->row( $store ) );
        $db->shouldNotReceive( 'query' );
        \WP_Mock::userFunction( 'wp_cache_delete', array( 'times' => 0 ) );

        $this->assertTrue( ( new FormFieldMapper() )->save_form_mapping( 'ninja-forms', '1', 'Contact', array( 'email' => 'email' ) ) );
    }

    public function testFailedWriteIsNotReportedAsSuccess() {
        $db = $this->mock_database();
        $this->expect_snapshots( $db, $this->row( array() ) );
        $this->expect_update( $db, array(), array( 'ninja-forms' => array( 1 => $this->entry( 'Contact' ) ) ), false );
        \WP_Mock::userFunction( 'wp_cache_delete', array( 'times' => 0 ) );

        $this->assertFalse( ( new FormFieldMapper() )->save_form_mapping( 'ninja-forms', '1', 'Contact', array( 'email' => 'email' ) ) );
    }

    public function testExhaustedConflictsAreNotReportedAsSuccess() {
        $db = $this->mock_database();
        $this->expect_snapshots( $db, ...array_fill( 0, 5, $this->row( array() ) ) );
        $this->expect_update( $db, array(), array( 'ninja-forms' => array( 1 => $this->entry( 'Contact' ) ) ), 0, 'no', 5 );
        \WP_Mock::userFunction( 'wp_cache_delete', array( 'times' => 0 ) );

        $this->assertFalse( ( new FormFieldMapper() )->save_form_mapping( 'ninja-forms', '1', 'Contact', array( 'email' => 'email' ) ) );
    }

    private function entry( $title ) {
        return array(
            'form_title' => $title,
            'rejected'   => false,
            'fields'     => array( 'email' => array( 'included' => true, 'target' => 'email' ) ),
        );
    }

    private function row( array $store, $autoload = 'no' ) {
        return (object) array( 'option_value' => serialize( $store ), 'autoload' => $autoload );
    }

    private function mock_database() {
        global $wpdb;
        $wpdb = \Mockery::mock();
        $wpdb->options = 'wp_options';
        $wpdb->last_error = '';
        \WP_Mock::userFunction( 'maybe_serialize', array( 'return' => static function ( $value ) { return serialize( $value ); } ) );
        \WP_Mock::userFunction( 'maybe_unserialize', array( 'return' => static function ( $value ) { return unserialize( $value ); } ) );
        return $wpdb;
    }

    private function expect_snapshots( $db, ...$snapshots ) {
        $db->shouldReceive( 'prepare' )->times( count( $snapshots ) )
            ->with( 'SELECT option_value, autoload FROM wp_options WHERE option_name = %s', self::KEY )
            ->andReturn( 'read fresh snapshot' );
        $db->shouldReceive( 'get_row' )->times( count( $snapshots ) )
            ->with( 'read fresh snapshot' )->andReturn( ...$snapshots );
    }

    private function expect_update( $db, array $before, array $after, $result, $autoload = 'no', $times = 1 ) {
        $prepared = serialize( $after );
        $db->shouldReceive( 'prepare' )->times( $times )->with(
            \Mockery::pattern( '/^UPDATE wp_options SET option_value = %s\s+WHERE option_name = %s AND CAST\(option_value AS BINARY\) = %s AND autoload = %s$/' ),
            $prepared,
            self::KEY,
            serialize( $before ),
            $autoload
        )->andReturn( $prepared );
        $db->shouldReceive( 'query' )->times( $times )->with( $prepared )->andReturn( $result );
    }

    private function expect_cache_invalidation( $autoload = false ) {
        foreach ( array( self::KEY, 'notoptions' ) as $key ) {
            \WP_Mock::userFunction( 'wp_cache_delete', array( 'args' => array( $key, 'options' ), 'times' => 1 ) );
        }
        \WP_Mock::userFunction( 'wp_cache_delete', array( 'args' => array( 'alloptions', 'options' ), 'times' => $autoload ? 1 : 0 ) );
    }
}
