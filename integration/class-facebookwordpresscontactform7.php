<?php
/**
 * Facebook Pixel Plugin FacebookWordpressContactForm7 class.
 *
 * This file contains the lead-tracking integration for Contact Form 7.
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

namespace FacebookPixelPlugin\Integration;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

use FacebookPixelPlugin\Core\FacebookPluginUtils;
use FacebookPixelPlugin\Utils\WordPressUtils;
use Override;

/**
 * Lead-tracking integration for the Contact Form 7 plugin.
 */
class FacebookWordpressContactForm7 extends TrackableLeadFormIntegrationBase {

    const PLUGIN_FILE      = 'contact-form-7/wp-contact-form-7.php';
    const INTEGRATION_NAME = 'contact-form-7';

    /** Whether automatic detection keeps the first match. */
    protected const FIRST_AUTO_MATCH_WINS = true;

    const AJAX_PIXEL_CONTAINER = 'contact_form_7_pxl_container';

    /**
     * Initialize the integration.
     *
     * @return void
     */
    protected function set_up_tracking() {
        // TODO: Make it configurable so internal users can choose to track/not track their actions.
        if ( FacebookPluginUtils::is_internal_user() ) {
            return;
        }
        add_action( 'wpcf7_submit', array( $this, 'capture_submitted_form' ), 10, 2 );

        $this->register_ajax_container( $this->get_listener_js() );
    }

    /**
     * Captures a successful Contact Form 7 submission and delivers a Lead event.
     *
     * @param \WPCF7_ContactForm $form   The submitted contact form.
     * @param array              $result The submission result data.
     * @return void
     */
    public function capture_submitted_form( $form, $result ) {
        $submit_failed = 'mail_sent' !== $result['status'];
        if ( $submit_failed || $this->is_form_rejected( $form ) ) {
            return;
        }

        // A submission that mail_sent should still be tracked even if reading the
        // form fields fails; fall back to an empty payload so the Lead fires.
        try {
            $lead_data = $this->extract_lead_data( $form );
        } catch ( \Exception $e ) {
            $lead_data = array();
        }

        $event = $this->generate_event( static::EVENT_NAME, $lead_data );

        // Contact Form 7 submits in the background, so the browser event rides
        // the feedback response. Modern CF7 (>= 5.2) posts to its REST endpoint
        // rather than admin-ajax, hence the REST-aware check: wp_doing_ajax()
        // alone would send us down the inline path, whose wp_footer flush never
        // runs on a REST request, and the browser Lead would be lost.
        $is_background_submit = WordPressUtils::is_ajax_or_rest_request();
        if ( $is_background_submit ) {
            $this->deliver( $event, self::BROWSER_AJAX, self::SERVER_SYNC, array( $event ) );
        } else {
            $this->deliver( $event );
        }
    }

    /**
     * Injects the Lead pixel code into the Contact Form 7 AJAX feedback response
     * so the footer listener can eval it.
     *
     * @param array $args Arguments from deliver(); $args[0] is the Lead event.
     * @throws \Exception When the request is neither AJAX nor REST, or no event is provided.
     * @return void
     */
    #[Override]
    protected function deliver_ajax_browser_event( $args ) {
        if ( ! WordPressUtils::is_ajax_or_rest_request() ) {
            throw new \Exception( 'This request is not an AJAX or REST request.' );
        }
        if ( empty( $args ) ) {
            throw new \Exception( '$args cannot be empty.' );
        }
        $event        = $args[0];
        $pixel_code   = $this->generate_pixel_script_for_ajax( $event, false );
        $response_key = self::AJAX_PIXEL_CONTAINER;
        WordPressUtils::register_filter_hooks(
            array( 'wpcf7_feedback_response' ),
            function ( $response ) use ( $pixel_code, $response_key ) {
                return $this->add_tracking_code_to_ajax_response( $response, $pixel_code, $response_key );
            }
        );
    }

    /**
     * Returns the Contact Form 7 listener JavaScript: on wpcf7mailsent it hands
     * the API response object to the shared fbHandleResponse() helper.
     *
     * @return string The listener JavaScript.
     */
    private function get_listener_js() {
        $response_key = self::AJAX_PIXEL_CONTAINER;
        return <<<JS
        (function () {
            function fbHandleResponse(response) {
                var code = response && response['{$response_key}'];
                if (!code) {
                    return;
                }
                try {
                    new Function(code)();
                } catch (e) {
                    if (window.console && console.warn) {
                        console.warn('Meta Pixel eval failed. Please check if your pixel is connected.', e);
                    }
                }
            }
            document.addEventListener('wpcf7mailsent', function (event) {
                if (event.detail) {
                    fbHandleResponse(event.detail.apiResponse);
                }
            }, false);
        })();
        JS;
    }

    /**
     * Reads the form id from the plugin submit-hook arguments.
     *
     * @param mixed ...$args The plugin submit-hook arguments.
     * @return mixed The Contact Form 7 form identifier.
     */
    protected function get_form_id( ...$args ) {
        $form = $args[0];
        return $form->id();
    }

    /**
     * Yields the submitted form fields as normalized parameter rows.
     *
     * @param mixed ...$args The plugin submit-hook arguments.
     * @return \Generator Normalized form-parameter rows.
     */
    protected function get_form_param_iterator( ...$args ) {
        $form = $args[0];
        foreach ( $form->scan_form_tags() as $tag ) {
            $tag_name = $tag->name;
            $value    = WordPressUtils::get_from_post( $tag->name );

            if ( empty( $value ) ) {
                continue;
            }
            yield self::get_iterator_yield_output(
                $tag_name,
                $tag->basetype,
                $value
            );
        }
    }

    /**
     * Hard-coded extraction of Lead data used when no mapping is configured.
     *
     * @param iterable $form_param_iterator Normalized form-parameter rows.
     * @return array Normalized lead data keyed by Lead parameter name.
     */
    protected function extract_lead_data_fallback( $form_param_iterator ) {
        $result = array();
        foreach ( $form_param_iterator as $form_param ) {
            if ( empty( $form_param ) ) {
                continue;
            }
            $type  = $form_param['type'];
            $value = $form_param['value'];

            // Keep the first non-empty match for each Lead parameter.
            if ( 'text' === $type ) {
                if ( strpos( strtolower( $form_param['name'] ), 'name' ) !== false ) {
                    $result += $this->expand_compound_lead_param( 'full_name', $value );
                }
            } elseif ( 'tel' === $type ) {
                $result += array( 'phone' => $value );
            } elseif ( 'email' === $type ) {
                $result += array( 'email' => $value );
            }
        }
        return $result;
    }

    /**
     * This integration supports form field mapping.
     *
     * @return bool
     */
    public function supports_field_mapping() {
        return true;
    }

    /**
     * Whether the Contact Form 7 API is loaded.
     *
     * @return bool
     */
    protected function is_form_plugin_loaded() {
        return class_exists( '\WPCF7_ContactForm' );
    }

    /**
     * Contact Form 7 stores forms as wpcf7_contact_form posts.
     *
     * @return string[]
     */
    public function get_form_change_hooks() {
        return array( 'save_post_wpcf7_contact_form' );
    }

    /**
     * Human-readable integration name for the field mapping screen.
     *
     * @return string
     */
    public function get_integration_label() {
        return 'Contact Form 7';
    }

    /**
     * The URL of Contact Form 7's editor for a form, as its forms list links
     * it.
     *
     * @param string $form_id The native form id.
     * @return string
     */
    public function get_form_edit_url( $form_id ) {
        return admin_url( 'admin.php?page=wpcf7&post=' . absint( $form_id ) . '&action=edit' );
    }

    /**
     * Returns all Contact Form 7 forms.
     *
     * @return iterable
     */
    protected function fetch_forms() {
        return \WPCF7_ContactForm::find();
    }

    /**
     * Maps a Contact Form 7 form to id + title.
     *
     * @param mixed $raw_form A WPCF7_ContactForm.
     * @return array
     */
    protected function map_form( $raw_form ) {
        return array(
            'id'    => $raw_form->id(),
            'title' => $raw_form->title(),
        );
    }

    /**
     * Returns a Contact Form 7 form's tags.
     *
     * @param string $form_id The form id.
     * @return iterable
     */
    protected function fetch_form_fields( $form_id ) {
        $form = \WPCF7_ContactForm::get_instance( $form_id );
        return empty( $form ) ? array() : $form->scan_form_tags();
    }

    /**
     * Maps a Contact Form 7 tag to a field. The id is the tag name, which
     * get_form_param_iterator() yields as the row name.
     *
     * @param mixed $raw_field A WPCF7_FormTag.
     * @return array|null
     */
    protected function map_field( $raw_field ) {
        $name     = isset( $raw_field->name ) ? (string) $raw_field->name : '';
        $basetype = isset( $raw_field->basetype ) ? (string) $raw_field->basetype : '';
        if ( '' === $name || in_array( $basetype, array( '', 'submit' ), true ) ) {
            return null;
        }
        return array(
            'id'    => $name,
            'label' => $name,
            'type'  => $basetype,
        );
    }

    /**
     * Suggests a target for a Contact Form 7 tag, following
     * extract_lead_data_fallback(): email and tel tags by type, and a text tag
     * whose name contains "name" as the full name.
     *
     * @param mixed $raw_field A WPCF7_FormTag.
     * @return string|null
     */
    protected function suggest_field_target( $raw_field ) {
        $name     = isset( $raw_field->name ) ? strtolower( (string) $raw_field->name ) : '';
        $basetype = isset( $raw_field->basetype ) ? (string) $raw_field->basetype : '';
        if ( 'email' === $basetype ) {
            return 'email';
        }
        if ( 'tel' === $basetype ) {
            return 'phone';
        }
        if ( 'text' === $basetype && false !== strpos( $name, 'name' ) ) {
            return 'full_name';
        }
        return null;
    }
}
