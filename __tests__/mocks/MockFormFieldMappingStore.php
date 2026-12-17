<?php
/**
 * Facebook Pixel Plugin MockFormFieldMappingStore class.
 *
 * In-memory form field mapping store for tests.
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

namespace FacebookPixelPlugin\Tests\Mocks;

use FacebookPixelPlugin\Core\FormFieldMappingStore;

/**
 * MockFormFieldMappingStore class.
 */
final class MockFormFieldMappingStore implements FormFieldMappingStore {
    /**
     * The stored mappings.
     *
     * @var array
     */
    public $data;

    /**
     * Number of write() calls.
     *
     * @var int
     */
    public $writes = 0;

    /**
     * Constructor.
     *
     * @param array $data Initial store contents.
     */
    public function __construct( array $data = array() ) {
        $this->data = $data;
    }

    /**
     * Reads the full mapping store.
     *
     * @return array
     */
    public function read() {
        return $this->data;
    }

    /**
     * Applies a change to the in-memory store.
     *
     * @param callable $change Receives the current store and returns the updated store.
     * @return bool
     */
    public function mutate( callable $change ) {
        $updated = $change( $this->data );
        if ( $updated !== $this->data ) {
            ++$this->writes;
            $this->data = $updated;
        }
        return true;
    }
}
