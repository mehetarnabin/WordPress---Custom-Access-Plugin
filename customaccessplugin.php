<?php

/**
 * Plugin Name:       Premium Access Manager
 * Plugin URI:        https://example.com/premium-access-manager
 * Description:       Manages premium access for specific pages and users. Allows administrators to restrict content to premium members only.
 * Version:           1.0.0
 * Author:            Nabin Rawat
 * Author URI:        https://example.com
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       premium-access-manager
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Tested up to:      6.4
 * Requires PHP:      7.4
 */

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class Premium_Access_Manager
{

    /**
     * Constructor: Initializes all WordPress hooks.
     * 
     * DECISION: All hook registrations are centralize in the constructor to keep the global namespace clean.
     * We pass an array `[$this, 'method_name']` which is the standard OOP way to hook class methods in WordPress.
     */
    public function __construct()
    {
        // Meta Box hooks: 'add_meta_boxes' fires when edit screens are loading.
        // 'save_post' fires anytime a post is saved or updated.
        add_action('add_meta_boxes', [$this, 'add_premium_meta_box']);
        add_action('save_post', [$this, 'save_premium_meta_box_data']);

        // Admin Interface hooks: 'admin_menu' is specifically for adding items to the WP sidebar.
        // 'admin_init' is used to process our form submissions securely before the page renders.
        add_action('admin_menu', [$this, 'add_premium_users_page']);
        add_action('admin_init', [$this, 'handle_premium_user_update']);

        // Access Controller hooks: 'template_redirect' fires right before the template is loaded.
        // This is the optimal, standard hook for checking access and redirecting traffic.
        add_action('template_redirect', [$this, 'restrict_premium_pages']);

        // REST API hooks: 'rest_api_init' is the mandatory hook for registering custom endpoints.
        add_action('rest_api_init', [$this, 'register_premium_api_endpoint']);
    }

    /**
     * Plugin Activation Hook
     * 
     * DECISION: Creating a dedicated 'Premium Required' page upon activation guarantees 
     * that our redirection logic (in template_redirect) always has a valid destination 
     * without forcing the user to manually create one.
     */
    public static function activate()
    {
        // Create the 'Premium Required' page if it doesn't exist
        $page_title = 'Premium Required';
        $page_content = 'This page is restricted to Premium Members only. Please log in or upgrade your account to view this content.';

        $page_check = get_page_by_title($page_title);

        $page_data = array(
            'post_type'    => 'page',
            'post_title'   => $page_title,
            'post_content' => $page_content,
            'post_status'  => 'publish',
            'post_author'  => 1,
        );

        if (! isset($page_check->ID)) {
            $page_id = wp_insert_post($page_data);
            // Store the ID so we know which page is our default redirect page.
            if (! is_wp_error($page_id)) {
                update_option('premium_access_redirect_page_id', $page_id);
            }
        }

        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
     * Plugin Deactivation Hook
     * 
     * DECISION: We flush rewrite rules on deactivation to clean up any cached routes. 
     * We intentionally DO NOT delete the 'Premium Required' page or the meta data, 
     * as doing so on deactivation is a bad practice (the user might just be temporarily disabling the plugin).
     * Data destruction should only happen on 'uninstall'.
     */
    public static function deactivate()
    {
        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
     * A. Meta Box: "Restrict to Premium Members"
     * 
     * DECISION: Uses the native `add_meta_box()` function. We bind this specifically 
     * to the 'page' post type as required by the brief. The 'side' context places it 
     * cleanly in the right-hand sidebar of the block/classic editor.
     */
    public function add_premium_meta_box()
    {
        add_meta_box(
            'premium_access_meta_box',
            __('Premium Access Restriction', 'premium-access-manager'),
            [$this, 'render_premium_meta_box'],
            'page', // Only on pages
            'side',
            'default'
        );
    }

    /**
     * Callback to render the HTML inside the Meta Box.
     * 
     * DECISION: Always include a nonce field (`wp_nonce_field`) when rendering custom forms 
     * in the admin area. This prevents CSRF attacks during the save routine.
     * We use `get_post_meta()` to retrieve the current state, and the native `checked()` 
     * function to safely output the 'checked' attribute for the input.
     * 
     * @param WP_Post $post The current post object being edited.
     */
    public function render_premium_meta_box($post)
    {
        // Add a nonce field so we can check for it later.
        wp_nonce_field('premium_access_save_data', 'premium_access_meta_box_nonce');

        $value = get_post_meta($post->ID, '_is_premium_restricted', true);

        echo '<label for="premium_access_field">';
        echo '<input type="checkbox" id="premium_access_field" name="premium_access_field" value="yes" ' . checked($value, 'yes', false) . ' />';
        _e(' Restrict this page to Premium Members', 'premium-access-manager');
        echo '</label>';
    }

    /**
     * Hooked to 'save_post' to persist the meta box choice.
     * 
     * DECISION/SECURITY: This is heavily secured:
     * 1. Nonce presence check (Is it our form?)
     * 2. Nonce verification using `wp_verify_nonce()` (Is it a valid submission?)
     * 3. Autosave check (Don't overwrite data when WordPress autosaves in the background)
     * 4. Capability check via `current_user_can()` (Does this specific user have permission to edit this page?)
     * 5. Sanitization using `sanitize_text_field()` and `wp_unslash()` (Never trust user input).
     * 
     * We strictly use `update_post_meta()` and `delete_post_meta()` instead of direct SQL.
     * 
     * @param int $post_id The ID of the post being saved.
     */
    public function save_premium_meta_box_data($post_id)
    {
        // Check if our nonce is set.
        if (! isset($_POST['premium_access_meta_box_nonce'])) {
            return;
        }

        // Verify that the nonce is valid.
        if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['premium_access_meta_box_nonce'])), 'premium_access_save_data')) {
            return;
        }

        // If this is an autosave, our form has not been submitted, so we don't want to do anything.
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Check the user's permissions.
        if (isset($_POST['post_type']) && 'page' == sanitize_text_field(wp_unslash($_POST['post_type']))) {
            if (! current_user_can('edit_page', $post_id)) {
                return;
            }
        } else {
            if (! current_user_can('edit_post', $post_id)) {
                return;
            }
        }

        /* OK, it's safe for us to save the data now. */

        // Update the meta field in the database.
        if (isset($_POST['premium_access_field']) && 'yes' === sanitize_text_field(wp_unslash($_POST['premium_access_field']))) {
            update_post_meta($post_id, '_is_premium_restricted', 'yes');
        } else {
            delete_post_meta($post_id, '_is_premium_restricted');
        }
    }

    /**
     * B. Admin Interface: Premium User Management
     * 
     * DECISION: Uses `add_users_page()` to add a submenu item under the native "Users" menu.
     * The capability is set to 'manage_options' ensuring only Administrators can access it.
     */
    public function add_premium_users_page()
    {
        add_users_page(
            __('Premium Users', 'premium-access-manager'),
            __('Premium Users', 'premium-access-manager'),
            'manage_options',
            'premium-user-manager',
            [$this, 'render_premium_users_page']
        );
    }

    /**
     * Hooked to 'admin_init' to intercept and process our user management form.
     * 
     * DECISION: By processing the form on `admin_init` before the page renders, we can cleanly 
     * redirect the user back to the page with an `updated=true` flag.
     * 
     * SECURITY: We verify the nonce using `check_admin_referer()` and enforce permissions 
     * with `current_user_can('manage_options')`. Input is mapped through `intval()` 
     * to guarantee we are only working with integers (User IDs).
     */
    public function handle_premium_user_update()
    {
        if (isset($_POST['premium_user_manager_action']) && $_POST['premium_user_manager_action'] === 'update_users') {
            if (! check_admin_referer('update_premium_users_nonce', 'premium_users_nonce')) {
                wp_die(__('Security check failed.', 'premium-access-manager'));
            }

            if (! current_user_can('manage_options')) {
                wp_die(__('You do not have permission to manage users.', 'premium-access-manager'));
            }

            $premium_users = isset($_POST['premium_users']) ? array_map('intval', wp_unslash($_POST['premium_users'])) : [];

            // Get all users to process based on what was submitted
            $all_users_query = new WP_User_Query(['fields' => 'ID']);
            $all_user_ids   = $all_users_query->get_results();

            foreach ($all_user_ids as $user_id) {
                if (in_array($user_id, $premium_users, true)) {
                    update_user_meta($user_id, '_is_premium_user', 'yes');
                } else {
                    delete_user_meta($user_id, '_is_premium_user');
                }
            }

            // Redirect back with success message
            wp_redirect(add_query_arg(['page' => 'premium-user-manager', 'updated' => 'true'], admin_url('users.php')));
            exit;
        }
    }

    /**
     * Renders the HTML table for the Premium Users managing page.
     * 
     * DECISION: We mimic the native WordPress UI by using standard internal CSS classes 
     * like `wp-list-table`, `widefat`, `fixed`, `striped`, and `notice`.
     * We use `get_users()` to fetch all users instead of a direct DB query, adhering 
     * to the strict challenge constraint. We use `esc_html()` and `esc_attr()` heavily 
     * to prevent XSS vulnerabilities when outputting user data.
     */
    public function render_premium_users_page()
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        if (isset($_GET['updated']) && $_GET['updated'] === 'true') {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Premium users updated successfully.', 'premium-access-manager') . '</p></div>';
        }

        $users = get_users();

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Premium User Management', 'premium-access-manager') . '</h1>';
        echo '<form method="post" action="">'; // Action defaults to the current menu page
        wp_nonce_field('update_premium_users_nonce', 'premium_users_nonce');
        echo '<input type="hidden" name="premium_user_manager_action" value="update_users" />';

        echo '<table class="wp-list-table widefat fixed striped users">';
        echo '<thead>';
        echo '<tr>';
        echo '<th scope="col" id="cb" class="manage-column column-cb check-column"><input type="checkbox" id="cb-select-all-1"></th>';
        echo '<th scope="col" id="username" class="manage-column column-username">' . esc_html__('Username', 'premium-access-manager') . '</th>';
        echo '<th scope="col" id="name" class="manage-column column-name">' . esc_html__('Name', 'premium-access-manager') . '</th>';
        echo '<th scope="col" id="email" class="manage-column column-email">' . esc_html__('Email', 'premium-access-manager') . '</th>';
        echo '<th scope="col" id="premium" class="manage-column column-premium">' . esc_html__('Premium Status', 'premium-access-manager') . '</th>';
        echo '</tr>';
        echo '</thead>';
        echo '<tbody id="the-list" data-wp-lists="list:user">';

        foreach ($users as $user) {
            $is_premium = get_user_meta($user->ID, '_is_premium_user', true) === 'yes';

            echo '<tr id="user-' . esc_attr($user->ID) . '">';
            echo '<th scope="row" class="check-column">';
            echo '<input type="checkbox" name="premium_users[]" id="user_' . esc_attr($user->ID) . '" value="' . esc_attr($user->ID) . '" ' . checked($is_premium, true, false) . ' />';
            echo '</th>';
            echo '<td class="username column-username has-row-actions column-primary" data-colname="Username">';
            echo '<strong>' . esc_html($user->user_login) . '</strong>';
            echo '</td>';
            echo '<td class="name column-name" data-colname="Name">' . esc_html($user->first_name . ' ' . $user->last_name) . '</td>';
            echo '<td class="email column-email" data-colname="Email"><a href="mailto:' . esc_attr($user->user_email) . '">' . esc_html($user->user_email) . '</a></td>';
            echo '<td class="premium column-premium" data-colname="Premium Status">';
            echo $is_premium ? '<span class="dashicons dashicons-yes-alt" style="color: green;"></span> ' . esc_html__('Premium', 'premium-access-manager') : '<span class="dashicons dashicons-dismiss" style="color: gray;"></span> ' . esc_html__('Standard', 'premium-access-manager');
            echo '</td>';
            echo '</tr>';
        }

        echo '</tbody>';
        echo '</table>';

        submit_button(__('Save Premium Access', 'premium-access-manager'));
        echo '</form>';
        echo '</div>';
    }

    /**
     * C. Access Controller: The Gatekeeper
     * 
     * DECISION: Hooked into `template_redirect`, which executes just before WordPress 
     * decides which template file to load. It's the standard, safest place to redirect.
     * We dynamically retrieve the redirect page ID we saved on activation, falling back 
     * securely to a string URL if necessary. `exit;` is mandatory after `wp_redirect` 
     * to prevent the rest of the page from executing in the background.
     */
    public function restrict_premium_pages()
    {
        if (is_page()) {
            global $post;
            $is_restricted = get_post_meta($post->ID, '_is_premium_restricted', true);

            if ($is_restricted === 'yes') {
                $has_access = false;

                if (is_user_logged_in()) {
                    $user_id = get_current_user_id();
                    $is_premium_user = get_user_meta($user_id, '_is_premium_user', true);
                    if ($is_premium_user === 'yes') {
                        $has_access = true;
                    }
                }

                if (! $has_access) {
                    $redirect_page_id = get_option('premium_access_redirect_page_id');
                    $redirect_url = $redirect_page_id ? get_permalink($redirect_page_id) : site_url('/premium-required');

                    wp_redirect($redirect_url);
                    exit; // Exit to stop script execution during redirect
                }
            }
        }
    }

    /**
     * D. Custom REST API Endpoint
     * 
     * DECISION: Registers a route under `myplugin/v1` namespace.
     * We ensure strict security by using `permission_callback`. By returning 
     * `current_user_can('manage_options')`, WordPress natively handles the requirement 
     * that this must be authenticated (e.g., via Application Passwords), easily declining 
     * public requests without us having to write custom authentication headers logic.
     */
    public function register_premium_api_endpoint()
    {
        register_rest_route('myplugin/v1', '/premium-pages', [
            'methods'  => 'GET',
            'callback' => [$this, 'get_premium_pages'],
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
        ]);
    }

    /**
     * The callback function that processes the REST API GET request.
     * 
     * DECISION: Instead of querying the database directly with `$wpdb`, we strictly use 
     * `get_posts()` with a `meta_query` to find pages flagged as restricted. 
     * We use `'fields' => 'ids'` which highly optimizes the query by not loading full post objects.
     * Finally, `rest_ensure_response()` wraps our array in a proper WP_REST_Response object.
     * 
     * @param WP_REST_Request $request The incoming request object.
     * @return WP_REST_Response
     */
    public function get_premium_pages(WP_REST_Request $request)
    {
        $args = [
            'post_type'      => 'page',
            'posts_per_page' => -1,
            'meta_query'     => [
                [
                    'key'   => '_is_premium_restricted',
                    'value' => 'yes',
                ],
            ],
            'fields'         => 'ids', // Only get IDs
        ];

        $page_ids = get_posts($args);
        $premium_pages = [];

        if (! empty($page_ids)) {
            foreach ($page_ids as $page_id) {
                $premium_pages[] = [
                    'id'    => $page_id,
                    'title' => get_the_title($page_id),
                ];
            }
        }

        return rest_ensure_response($premium_pages);
    }
}

// Register Activation and Deactivation Hooks
register_activation_hook(__FILE__, ['Premium_Access_Manager', 'activate']);
register_deactivation_hook(__FILE__, ['Premium_Access_Manager', 'deactivate']);

new Premium_Access_Manager();
