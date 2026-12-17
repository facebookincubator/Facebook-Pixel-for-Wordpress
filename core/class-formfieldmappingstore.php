<?php
/**
 * Facebook Pixel Plugin FormFieldMappingStore interface.
 *
 * Storage seam for form field mappings, so the persistence backend can be
 * swapped (e.g. for an in-memory fake in tests).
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

namespace FacebookPixelPlugin\Core;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * Interface FormFieldMappingStore
 */
interface FormFieldMappingStore {
    /**
     * Reads the full mapping store.
     *
     * @return array The stored mappings (empty array when none).
     */
    public function read();

    /**
     * Applies a change to the latest mapping store. The callback must be safe
     * to run again if another request changes the store before it is saved.
     *
     * @param callable $change Receives the current store and returns the updated store.
     * @return bool True on success.
     */
    public function mutate( callable $change );
}
