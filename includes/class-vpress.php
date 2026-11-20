<?php

/**
 * The file that defines the core plugin class
 *
 * A class definition that includes attributes and functions used across both the
 * public-facing side of the site and the admin area.
 *
 * @link       https://gitlab.com/vpress/vpress-wp-plugin
 * @since      0.1.0
 *
 * @package    Vpress
 * @subpackage Vpress/includes
 */

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      0.1.0
 * @package    Vpress
 * @subpackage Vpress/includes
 * @author     D4 <info@data4.mx>
 */
class Vpress {

	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    0.1.0
	 * @access   protected
	 * @var      Vpress_Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    0.1.0
	 * @access   protected
	 * @var      string    $plugin_name    The string used to uniquely identify this plugin.
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @since    0.1.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected $version;
	
	/**
	 * Node js client location.
	 *
	 * @since    0.1.0
	 * @access   protected
	 * @var      string    $client    Node js client location.
	 */
	protected $client;

	/**
	 * Define the core functionality of the plugin.
	 *
	 * Set the plugin name and the plugin version that can be used throughout the plugin.
	 * Load the dependencies, define the locale, and set the hooks for the admin area and
	 * the public-facing side of the site.
	 *
	 * @since    0.1.0
	 */
	public function __construct() {
		if ( defined( 'VPRESS_VERSION' ) ) {
			$this->version = VPRESS_VERSION;
		} else {
			$this->version = '0.2.0';
		}
		$this->plugin_name = 'vpress';
		$this->client = $this->is_develop_serve('5180');
		// Share the dev/prod decision with procedural code (e.g. the public
		// figure renderer) without repeating the port probe.
		add_filter( 'vpress_client', array( $this, 'get_client' ) );
		$this->load_dependencies();
		$this->set_locale();
		$this->define_admin_hooks();
		$this->define_public_hooks();
		$this->define_block_hooks();

	}

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Include the following files that make up the plugin:
	 *
	 * - Vpress_Loader. Orchestrates the hooks of the plugin.
	 * - Vpress_i18n. Defines internationalization functionality.
	 * - Vpress_Admin. Defines all hooks for the admin area.
	 * - Vpress_Public. Defines all hooks for the public side of the site.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    0.1.0
	 * @access   private
	 */
	private function load_dependencies() {

		/**
		 * The class responsible for orchestrating the actions and filters of the
		 * core plugin.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-loader.php';

		/**
		 * The class responsible for defining internationalization functionality
		 * of the plugin.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-i18n.php';

		/**
		 * The class responsible for defining all actions that occur in the admin area.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-vpress-admin.php';

		/**
		 * The class responsible for defining all actions that occur in the public-facing
		 * side of the site.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'public/class-vpress-public.php';

		/**
		 * Vpress Shortcode
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-figure.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-figure-text.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-figure-source.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/vpress-shortcode.php';

		/**
		 * Vpress blocks (vpress/chart, vpress/story, vpress/story-step)
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-story.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-blocks.php';

		/**
		 * Vpress API
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'api/index.php';

		/**
		 * Schema upgrades and the live-sources refresh schedule.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-vpress-upgrader.php';
		add_action( 'plugins_loaded', 'vpress_maybe_upgrade_db' );
		add_action( 'init', 'vpress_schedule_refresh' );

		$this->loader = new Vpress_Loader();

	}

	/**
	 * Define the locale for this plugin for internationalization.
	 *
	 * Uses the Vpress_i18n class in order to set the domain and to register the hook
	 * with WordPress.
	 *
	 * @since    0.1.0
	 * @access   private
	 */
	private function set_locale() {

		$plugin_i18n = new Vpress_i18n();

		$this->loader->add_action( 'plugins_loaded', $plugin_i18n, 'load_plugin_textdomain' );

	}

	/**
	 * Register all of the hooks related to the admin area functionality
	 * of the plugin.
	 *
	 * @since    0.1.0
	 * @access   private
	 */
	private function define_admin_hooks() {

		$plugin_admin = new Vpress_Admin( $this->get_plugin_name(), $this->get_version(), $this->client );

		$this->loader->add_action( 'admin_menu', $plugin_admin, 'admin_menu_vpress' );
		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_scripts' );
		$this->loader->add_filter( 'script_loader_tag', $plugin_admin, 'script_type_module', 10, 3 );
		
	}
	
	/**
	 * Register all of the hooks related to the public-facing functionality
	 * of the plugin.
	 *
	 * @since    0.1.0
	 * @access   private
	 */
	private function define_public_hooks() {
		
		$plugin_public = new Vpress_Public( $this->get_plugin_name(), $this->get_version(), $this->client );
		
		$this->loader->add_filter( 'query_vars', $plugin_public, 'add_chart_query');
		$this->loader->add_filter( 'template_include', $plugin_public, 'include_html');
		$this->loader->add_action('init', $plugin_public, 'add_chart_rule');
	}

	/**
	 * Register the block editor blocks.
	 *
	 * @since    0.3.0
	 * @access   private
	 */
	private function define_block_hooks() {
		$this->loader->add_action( 'init', 'Vpress_Blocks', 'register' );
	}

	/**
	 * Where the admin client loads from: the Vite dev server on $port when this
	 * is a development site and Vite answers there, the built admin/dist/
	 * bundle otherwise.
	 *
	 * @param     string|int $port Vite dev server port.
	 * @return    array      { env: 'dev'|'prod', location: string }.
	 */
	private function is_develop_serve( $port ) {
		if ( self::may_use_dev_server() && self::is_vite_dev_server( $port ) ) {
			return array(
				'env'      => 'dev',
				'location' => 'http://localhost:' . (int) $port,
			);
		}
		return array(
			'env'      => 'prod',
			'location' => plugin_dir_url( dirname( __FILE__ ) ) . 'admin/dist/',
		);
	}

	/**
	 * Whether this site looks for a Vite dev server at all.
	 *
	 * Only development sites do, so a production site never makes the probe
	 * request. The VPRESS_DEV_SERVER constant decides when it is defined (true
	 * or false); otherwise the WordPress environment type must be `local` or
	 * `development` (WP_ENVIRONMENT_TYPE).
	 *
	 * @since     0.4.0
	 * @return    bool
	 */
	private static function may_use_dev_server() {
		if ( defined( 'VPRESS_DEV_SERVER' ) ) {
			return (bool) VPRESS_DEV_SERVER;
		}
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/**
	 * Is a *Vite* dev server answering on $port?
	 *
	 * An open port is not proof. Any other project's dev server can hold it,
	 * and loading its HTML 404 as an ES module leaves the admin screen blank
	 * with no PHP error and nothing in the WordPress log. So ask for Vite's own
	 * client module and require a JavaScript 200 back.
	 *
	 * @since     0.4.0
	 * @param     string|int $port Port to probe.
	 * @return    bool       True only when Vite itself answers.
	 */
	private static function is_vite_dev_server( $port ) {
		$response = wp_remote_get(
			'http://localhost:' . (int) $port . '/@vite/client',
			array(
				'timeout'     => 1,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		return false !== stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'javascript' );
	}

	/**
	 * The dev/prod client decision made once at boot by is_develop_serve().
	 *
	 * Exposed through the `vpress_client` filter.
	 *
	 * @return    array    { env: 'dev'|'prod', location: string }.
	 */
	public function get_client() {
		return $this->client;
	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    0.1.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     0.1.0
	 * @return    string    The name of the plugin.
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     0.1.0
	 * @return    Vpress_Loader    Orchestrates the hooks of the plugin.
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     0.1.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}

}
