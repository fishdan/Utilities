<?php
/**
 * Offline integration checks for fishdan Substack Publisher.
 *
 * Run from the WordPress install:
 *   wp eval-file wp-content/plugins/fishdan-substack/tests/run.php
 *
 * @package DFish\Substack
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable -- This is a standalone test harness, not plugin runtime code.

require dirname( __DIR__ ) . '/fishdan-substack.php';

use DFish\Substack\Admin;
use DFish\Substack\ApiClient;
use DFish\Substack\BlockConverter;
use DFish\Substack\ConversionException;
use DFish\Substack\Credentials;
use DFish\Substack\Options;
use DFish\Substack\Publisher;
use DFish\Substack\Updates;

$failures = 0;
$created  = array();
$temp_file = null;

function check( $condition, $message ) {
	global $failures;
	if ( $condition ) {
		echo "ok - {$message}\n";
		return;
	}

	++$failures;
	echo "not ok - {$message}\n";
}

function same( $expected, $actual, $message ) {
	check( $expected === $actual, $message . ( $expected === $actual ? '' : ' (values differ)' ) );
}

class Fake_Substack {
	public $draft_id = 100;
	public $slug     = 'test-post';
	public $published = false;
	public $email_sent_at = null;
	public $calls = array();
	public $fail_publish_after_processing = false;
	public $auth_fail = false;

	public function handle( $preempt, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'test.substack.com', 'other.substack.com', 'substack.com' ), true ) ) {
			return $preempt;
		}

		$method = strtoupper( $args['method'] );
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$body   = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;

		$this->calls[] = array(
			'method'  => $method,
			'path'    => $path,
			'payload' => $body,
			'headers' => $args['headers'] ?? array(),
		);

		if ( $this->auth_fail ) {
			return $this->response( array( 'error' => 'Unauthorized' ), 401 );
		}

		if ( 'GET' === $method && '/api/v1/user/profile/self' === $path ) {
			return $this->response(
				array(
					'id'               => 456,
					'publicationUsers' => array(
						array(
							'role'        => 'admin',
							'publication' => array(
								'id'        => 123,
								'subdomain' => 'test',
							),
						),
					),
				)
			);
		}

		if ( 'GET' === $method && '/api/v1/publication' === $path ) {
			return $this->response(
				array(
					'id'        => 123,
					'name'      => 'Test Publication',
					'subdomain' => 'test',
					'author_id' => 456,
				)
			);
		}

		if ( 'POST' === $method && '/api/v1/image' === $path ) {
			return $this->response( array( 'url' => 'https://substackcdn.com/image/test.png' ) );
		}

		if ( 'POST' === $method && '/api/v1/drafts' === $path ) {
			return $this->response(
				array(
					'id'   => $this->draft_id,
					'slug' => null,
				)
			);
		}

		if ( 'PUT' === $method && '/api/v1/drafts/' . $this->draft_id === $path ) {
			if ( isset( $body['slug'] ) ) {
				$this->slug = $body['slug'];
			}
			return $this->response( array() );
		}

		if ( 'GET' === $method && '/api/v1/drafts/' . $this->draft_id === $path ) {
			return $this->response(
				array(
					'id'            => $this->draft_id,
					'slug'          => $this->slug,
					'is_published'  => $this->published,
					'email_sent_at' => $this->email_sent_at,
				)
			);
		}

		if ( 'POST' === $method && '/api/v1/drafts/' . $this->draft_id . '/publish' === $path ) {
			$this->published    = true;
			$this->email_sent_at = '2026-12-16T12:00:00Z';
			if ( $this->fail_publish_after_processing ) {
				return $this->response( array( 'error' => 'Simulated gateway failure' ), 500 );
			}
			return $this->response( array( 'id' => $this->draft_id ) );
		}

		return $this->response( array( 'error' => 'No fake route for ' . $method . ' ' . $path ), 404 );
	}

	private function response( $data, $status = 200 ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $data ),
			'response' => array(
				'code'    => $status,
				'message' => $status >= 400 ? 'Error' : 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public function count( $method, $path ) {
		$count = 0;
		foreach ( $this->calls as $call ) {
			if ( $method === $call['method'] && $path === $call['path'] ) {
				++$count;
			}
		}
		return $count;
	}

	public function last_payload( $method, $path ) {
		$found = null;
		foreach ( $this->calls as $call ) {
			if ( $method === $call['method'] && $path === $call['path'] ) {
				$found = $call['payload'];
			}
		}
		return $found;
	}
}

function make_post( $content, $title = 'Test Post', $slug = 'test-post' ) {
	$id = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_excerpt' => 'A test subtitle',
			'post_content' => $content,
		),
		true
	);

	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}

	return $id;
}

function block_content() {
	return <<<'HTML'
<!-- wp:paragraph -->
<p>Hello <strong>bold</strong>, <em>italic</em>, <a href="https://example.com">link</a>, <code>code</code>.<br>Next line.</p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading">A heading</h2>
<!-- /wp:heading -->

<!-- wp:list -->
<ul class="wp-block-list"><!-- wp:list-item -->
<li>One</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li>Two</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->

<!-- wp:quote -->
<blockquote class="wp-block-quote"><!-- wp:paragraph -->
<p>Quoted text</p>
<!-- /wp:paragraph --></blockquote>
<!-- /wp:quote -->

<!-- wp:code -->
<pre class="wp-block-code"><code>&lt;?php echo "hello";</code></pre>
<!-- /wp:code -->

<!-- wp:separator -->
<hr class="wp-block-separator has-alpha-channel-opacity"/>
<!-- /wp:separator -->

<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>Grouped text</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
HTML;
}

$old_options     = get_option( Options::OPTION, null );
$old_credentials = get_option( Credentials::OPTION, null );
$fake            = new Fake_Substack();
$filter          = static function ( $preempt, $args, $url ) use ( $fake ) {
	return $fake->handle( $preempt, $args, $url );
};
add_filter( 'pre_http_request', $filter, 10, 3 );

try {
	Options::ensure_defaults();
	$credentials = new Credentials();
	$credentials->clear();
	$credentials->save( 'https://test.substack.com', 's%3Atest-cookie' );
	same( 's%3Atest-cookie', $credentials->session_token(), 'credentials encrypt and decrypt the cookie' );
	same( false, strpos( (string) get_option( Credentials::OPTION )['session_token'], 'test-cookie' ), 'stored option does not contain the plaintext cookie' );
	same( 'sabcdefghi', sanitize_text_field( 's%3Aabc%2Fdef%2Bghi' ), 'WordPress text sanitizer strips cookie percent encodings' );
	same( 's%3Aabc%2Fdef%2Bghi', Credentials::sanitize_session_token( " s%3Aabc%2Fdef%2Bghi \n" ), 'cookie sanitizer keeps percent encodings' );

	$api       = new ApiClient( $credentials );
	$converter = new BlockConverter();

	$converted = $converter->convert( block_content() );
	$types     = array_column( $converted['doc']['content'], 'type' );
	same(
		array( 'paragraph', 'heading', 'bullet_list', 'blockquote', 'code_block', 'horizontal_rule', 'paragraph' ),
		$types,
		'Gutenberg block mapping covers the supported blocks'
	);
	same( 2, $converted['doc']['content'][1]['attrs']['level'], 'heading level is retained' );
	same( 2, count( $converted['doc']['content'][2]['content'] ), 'list items are retained' );
	same( 'Quoted text', $converted['doc']['content'][3]['content'][0]['content'][0]['text'], 'quote contains a paragraph' );
	same( '<?php echo "hello";', $converted['doc']['content'][4]['content'][0]['text'], 'code entities are decoded' );
	same( 'Grouped text', $converted['doc']['content'][6]['content'][0]['text'], 'group inner blocks are converted' );

	$inline = $converted['doc']['content'][0]['content'];
	same( 'Hello ', $inline[0]['text'], 'inline text before a mark is retained' );
	same( array( array( 'type' => 'bold' ) ), $inline[1]['marks'], 'bold mark is converted' );
	same( array( array( 'type' => 'italic' ) ), $inline[3]['marks'], 'italic mark is converted' );
	same( 'link', $inline[5]['text'], 'link label is retained' );
	same( 'https://example.com', $inline[5]['marks'][0]['attrs']['href'], 'link URL is retained' );
	same( array( array( 'type' => 'code' ) ), $inline[7]['marks'], 'inline code mark is converted' );
	same( 'hard_break', $inline[9]['type'], 'line break is retained' );

	$table_failed = false;
	try {
		$converter->convert( "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>Cell</td></tr></tbody></table></figure>\n<!-- /wp:table -->" );
	} catch ( ConversionException $exception ) {
		$table_failed = false !== strpos( $exception->getMessage(), 'core/table' );
	}
	check( $table_failed, 'unsupported table blocks fail closed' );

	$html_failed = false;
	try {
		$converter->convert( "<!-- wp:html -->\n<iframe src=\"https://example.com\"></iframe>\n<!-- /wp:html -->" );
	} catch ( ConversionException $exception ) {
		$html_failed = false !== strpos( $exception->getMessage(), 'core/html' );
	}
	check( $html_failed, 'raw HTML blocks fail closed' );

	$options = Options::get();
	$options['mode']        = Options::MODE_DRAFT;
	$options['post_types']  = array( 'post' );
	$options['use_excerpt'] = true;
	$options['image_mode']  = Options::IMAGE_COVER_BODY;
	update_option( Options::OPTION, $options, false );

	$publisher = new Publisher( $credentials, $api, $converter );
	$post_id   = make_post( block_content() );
	$created[] = $post_id;

	$png       = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' );
	$temp_file = sys_get_temp_dir() . '/dfish-substack-' . wp_generate_uuid4() . '.png';
	file_put_contents( $temp_file, $png );
	check( is_readable( $temp_file ), 'test featured image can be created' );

	$attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'Test image',
			'post_status'    => 'inherit',
		),
		$temp_file,
		$post_id
	);
	update_post_meta( $attachment_id, '_wp_attached_file', $temp_file );
	set_post_thumbnail( $post_id, $attachment_id );
	$created[] = $attachment_id;

	$post = get_post( $post_id );
	$publisher->on_transition( 'publish', 'draft', $post );
	same( Publisher::STATE_QUEUED, $publisher->status( $post_id )['state'], 'first publication queues the post' );
	$publisher->process( $post_id );

	$status = $publisher->status( $post_id );
	same( Publisher::STATE_DRAFT, $status['state'], 'draft mode creates a Substack draft' );
	same( 100, $status['post_id'], 'Substack draft ID is stored on the WordPress post' );
	same( 'test-post', $status['slug'], 'WordPress slug is enforced on Substack' );
	same( 0, $fake->count( 'POST', '/api/v1/drafts/100/publish' ), 'draft mode never calls publish' );
	same( 1, $fake->count( 'POST', '/api/v1/image' ), 'featured image is uploaded once' );
	same( 1, $fake->count( 'POST', '/api/v1/drafts' ), 'one draft is created' );

	$cookie_header = '';
	foreach ( $fake->calls as $call ) {
		if ( ! empty( $call['headers']['Cookie'] ) ) {
			$cookie_header = (string) $call['headers']['Cookie'];
			break;
		}
	}
	check( false !== strpos( $cookie_header, 'substack.sid=' ), 'requests send the substack.sid cookie' );
	check( false !== strpos( $cookie_header, 'connect.sid=' ), 'requests also send the connect.sid fallback' );

	$payload = $fake->last_payload( 'POST', '/api/v1/drafts' );
	same( 'Test Post', $payload['draft_title'], 'draft title comes from WordPress' );
	same( 'A test subtitle', $payload['draft_subtitle'], 'draft subtitle comes from the excerpt' );
	same( 'https://substackcdn.com/image/test.png', $payload['cover_image'], 'cover image is set' );
	same( 456, $payload['draft_bylines'][0]['id'], 'draft byline uses the discovered Substack user' );

	$body = json_decode( $payload['draft_body'], true );
	same( 'captionedImage', $body['content'][0]['type'], 'featured image is inserted at the top of the body' );
	same( 'https://substackcdn.com/image/test.png', $body['content'][0]['content'][0]['attrs']['src'], 'body image uses the Substack CDN URL' );

	$options['mode'] = Options::MODE_PUBLISH_EMAIL;
	update_option( Options::OPTION, $options, false );
	$publisher->retry( $post_id );

	$status = $publisher->status( $post_id );
	same( Publisher::STATE_PUBLISHED, $status['state'], 'publish mode marks the post published' );
	same( 1, $fake->count( 'POST', '/api/v1/drafts/100/publish' ), 'publish is called once' );
	same( '2026-12-16T12:00:00Z', $status['email_sent_at'], 'email timestamp is recorded' );
	same( 'https://test.substack.com/p/test-post', $status['url'], 'live Substack URL is recorded' );

	$publish_payload = $fake->last_payload( 'POST', '/api/v1/drafts/100/publish' );
	same( true, $publish_payload['send'], 'publish payload requests subscriber email' );
	same( false, $publish_payload['share_automatically'], 'automatic social sharing stays off' );

	$publisher->retry( $post_id );
	same( 1, $fake->count( 'POST', '/api/v1/drafts/100/publish' ), 'a second retry never sends another email' );

	// A gateway error after Substack actually published must not be retried.
	$fake->draft_id                    = 101;
	$fake->slug                        = 'ambiguous-post';
	$fake->published                   = false;
	$fake->email_sent_at               = null;
	$fake->fail_publish_after_processing = true;
	$ambiguous_id                      = make_post( block_content(), 'Ambiguous Post', 'ambiguous-post' );
	$created[]                         = $ambiguous_id;
	$publisher->on_transition( 'publish', 'draft', get_post( $ambiguous_id ) );
	$publisher->process( $ambiguous_id );
	same( Publisher::STATE_PUBLISHED, $publisher->status( $ambiguous_id )['state'], 'ambiguous publish is reconciled as published' );
	same( 1, $fake->count( 'POST', '/api/v1/drafts/101/publish' ), 'ambiguous publish is not retried' );
	$fake->fail_publish_after_processing = false;

	// Unsupported content must not make any HTTP request at all.
	$fake->calls = array();
	$bad_id      = make_post(
		"<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>Cell</td></tr></tbody></table></figure>\n<!-- /wp:table -->",
		'Unsupported Post',
		'unsupported-post'
	);
	$created[] = $bad_id;
	$publisher->on_transition( 'publish', 'draft', get_post( $bad_id ) );
	$publisher->process( $bad_id );
	same( Publisher::STATE_NEEDS_REVIEW, $publisher->status( $bad_id )['state'], 'unsupported content needs review' );
	same( 0, count( $fake->calls ), 'unsupported content sends no Substack requests' );

	$admin_user = get_user_by( 'login', 'admin' );
	check( $admin_user instanceof WP_User, 'local WordPress admin user exists for button checks' );
	wp_set_current_user( $admin_user->ID );

	$contributor_id = wp_insert_user(
		array(
			'user_login' => 'substack-contributor',
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => 'substack-contributor@example.com',
			'role'       => 'contributor',
		)
	);
	check( ! is_wp_error( $contributor_id ), 'contributor user can be created for capability checks' );

	$admin_ui = new Admin( $credentials, $api, $publisher );
	$credentials->save( 'https://test.substack.com', 's%3Atest-cookie' );

	$button_post_id = make_post( block_content(), 'Button Post', 'button-post' );
	$created[]      = $button_post_id;
	same(
		'https://test.substack.com/publish/posts/drafts',
		$admin_ui->dashboard_url( $button_post_id ),
		'posts without a stored draft link to the publication drafts list'
	);

	update_post_meta( $button_post_id, '_dfish_substack_post_id', 230306882 );
	same(
		'https://test.substack.com/publish/post/230306882',
		$admin_ui->dashboard_url( $button_post_id ),
		'draft ID without a stored edit URL builds the Substack editor URL'
	);

	update_post_meta( $button_post_id, '_dfish_substack_edit_url', 'https://test.substack.com/publish/post/230306882?saved=1' );
	same(
		'https://test.substack.com/publish/post/230306882?saved=1',
		$admin_ui->dashboard_url( $button_post_id ),
		'stored edit URL is preferred over a rebuilt editor URL'
	);

	update_post_meta( $button_post_id, '_dfish_substack_edit_url', 'javascript:alert(1)' );
	same(
		'https://test.substack.com/publish/post/230306882',
		$admin_ui->dashboard_url( $button_post_id ),
		'unusable stored edit URLs fall back to the draft ID'
	);

	update_post_meta( $button_post_id, '_dfish_substack_edit_url', 'https://test.substack.com/publish/post/230306882' );
	$publish_calls_before_button = $fake->count( 'POST', '/api/v1/drafts/100/publish' ) + $fake->count( 'POST', '/api/v1/drafts/101/publish' );
	ob_start();
	$admin_ui->render_meta_box( get_post( $button_post_id ) );
	$button_html = (string) ob_get_clean();
	check( false !== strpos( $button_html, 'Publish on Substack' ), 'publish_posts users see the Publish on Substack button' );
	check( false !== strpos( $button_html, 'href="https://test.substack.com/publish/post/230306882"' ), 'button href uses the escaped dashboard URL' );
	check( false !== strpos( $button_html, 'target="_blank"' ), 'button opens in a new tab' );
	check( false !== strpos( $button_html, 'rel="noopener noreferrer"' ), 'button sets noopener noreferrer' );
	same(
		$publish_calls_before_button,
		$fake->count( 'POST', '/api/v1/drafts/100/publish' ) + $fake->count( 'POST', '/api/v1/drafts/101/publish' ),
		'rendering the button does not publish on Substack'
	);

	update_post_meta( $button_post_id, '_dfish_substack_edit_url', 'https://test.substack.com/publish/post/1" onclick="alert(1)' );
	ob_start();
	$admin_ui->render_meta_box( get_post( $button_post_id ) );
	$escaped_html = (string) ob_get_clean();
	preg_match( '/<a class="button button-secondary" href="([^"]*)"[^>]*>Publish on Substack<\/a>/', $escaped_html, $escaped_match );
	check( ! empty( $escaped_match[1] ), 'escaped Publish on Substack button is still rendered' );
	check( false === strpos( $escaped_match[0], ' onclick=' ), 'button tag does not gain an onclick attribute from a stored URL' );
	check( false === strpos( $escaped_match[1], '"' ), 'button href does not contain a raw quote' );
	check( false === strpos( $escaped_html, 'publish/post/1"' ), 'button href is escaped' );

	wp_set_current_user( (int) $contributor_id );
	ob_start();
	$admin_ui->render_meta_box( get_post( $button_post_id ) );
	$contributor_html = (string) ob_get_clean();
	check( false === strpos( $contributor_html, 'Publish on Substack' ), 'users without publish_posts do not see the button' );
	wp_set_current_user( $admin_user->ID );

	if ( ! is_wp_error( $contributor_id ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $contributor_id );
	}

	same( '', Updates::github_repo(), 'update repository stays unset until the dedicated fishdan-plugins repo is configured' );
	same( '', Updates::repo_url(), 'update checker does not target fishdan/Utilities by default' );

	$reject_utilities = static function () {
		return 'fishdan/Utilities';
	};
	add_filter( 'dfish_substack_github_repo', $reject_utilities );
	same( '', Updates::github_repo(), 'fishdan/Utilities is rejected as the plugin update repository' );
	remove_filter( 'dfish_substack_github_repo', $reject_utilities );

	$use_dedicated_repo = static function () {
		return 'fishdan-plugins/fishdan-substack';
	};
	add_filter( 'dfish_substack_github_repo', $use_dedicated_repo );
	same( 'fishdan-plugins/fishdan-substack', Updates::github_repo(), 'update repository is configurable' );
	same( 'https://github.com/fishdan-plugins/fishdan-substack/', Updates::repo_url(), 'configured repository becomes the GitHub update URL' );

	if ( ! Updates::checker() ) {
		Updates::register();
	}
	check( is_object( Updates::checker() ), 'GitHub update checker is registered when a dedicated repository is configured' );
	$plugin_data = get_file_data(
		DFISH_SUBSTACK_FILE,
		array(
			'Version'   => 'Version',
			'UpdateURI' => 'Update URI',
		)
	);
	same( DFISH_SUBSTACK_VERSION, $plugin_data['Version'], 'plugin header Version matches the version constant' );
	same( 'https://github.com/fishdan-plugins', $plugin_data['UpdateURI'], 'plugin header points updates at the fishdan-plugins organization' );

	$team_passwords_release = (object) array(
		'tag_name' => 'v0.1',
		'assets'   => array(
			(object) array( 'name' => 'team-passwords-0.1.zip' ),
		),
	);
	check(
		! Updates::release_has_plugin_zip( '0.1', $team_passwords_release ),
		'Team Passwords releases are ignored by the Substack update filter'
	);

	$substack_release = (object) array(
		'tag_name' => 'v0.1.1',
		'assets'   => array(
			(object) array( 'name' => 'fishdan-substack.zip' ),
		),
	);
	check(
		Updates::release_has_plugin_zip( '0.1.1', $substack_release ),
		'releases with fishdan-substack.zip are accepted'
	);

	$strategies = Updates::only_github_releases(
		array(
			'latest_release' => 'release-strategy',
			'latest_tag'     => 'tag-strategy',
			'branch'         => 'branch-strategy',
		)
	);
	same( array( 'latest_release' => 'release-strategy' ), $strategies, 'update detection uses GitHub releases only' );

	$github_filter = static function ( $preempt, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 'api.github.com' !== $host ) {
			return $preempt;
		}

		$releases = array(
			array(
				'tag_name'   => 'v0.1',
				'draft'      => false,
				'prerelease' => false,
				'created_at' => '2025-08-08T18:19:46Z',
				'zipball_url'=> 'https://api.github.com/repos/fishdan-plugins/fishdan-substack/zipball/v0.1',
				'body'       => 'Unrelated asset',
				'assets'     => array(
					array(
						'name'                 => 'team-passwords-0.1.zip',
						'url'                  => 'https://api.github.com/repos/fishdan-plugins/fishdan-substack/releases/assets/1',
						'browser_download_url' => 'https://github.com/fishdan-plugins/fishdan-substack/releases/download/v0.1/team-passwords-0.1.zip',
						'download_count'       => 1,
					),
				),
			),
			array(
				'tag_name'   => 'v0.1.2',
				'draft'      => false,
				'prerelease' => false,
				'created_at' => '2026-12-24T18:00:00Z',
				'zipball_url'=> 'https://api.github.com/repos/fishdan-plugins/fishdan-substack/zipball/v0.1.2',
				'body'       => 'Substack publisher update',
				'assets'     => array(
					array(
						'name'                 => 'fishdan-substack.zip',
						'url'                  => 'https://api.github.com/repos/fishdan-plugins/fishdan-substack/releases/assets/2',
						'browser_download_url' => 'https://github.com/fishdan-plugins/fishdan-substack/releases/download/v0.1.2/fishdan-substack.zip',
						'download_count'       => 1,
					),
				),
			),
		);

		$body = null;
		if ( '/repos/fishdan-plugins/fishdan-substack/releases' === $path ) {
			$body = $releases;
		} elseif ( 0 === strpos( $path, '/repos/fishdan-plugins/fishdan-substack/contents/' ) ) {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( array( 'message' => 'Not Found' ) ),
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		if ( null === $body ) {
			return $preempt;
		}

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( 'pre_http_request', $github_filter, 9, 3 );
	$checker = Updates::checker();
	$checker->checkForUpdates();
	$available = $checker->getUpdate();
	check( is_object( $available ), 'a newer GitHub release is offered as a WordPress update' );
	if ( is_object( $available ) ) {
		same( '0.1.2', $available->version, 'update version comes from the matching release tag' );
		same(
			'https://github.com/fishdan-plugins/fishdan-substack/releases/download/v0.1.2/fishdan-substack.zip',
			$available->download_url,
			'update downloads the stable fishdan-substack.zip asset'
		);
	}
	remove_filter( 'pre_http_request', $github_filter, 9 );
	remove_filter( 'dfish_substack_github_repo', $use_dedicated_repo );

	// A URL change must not send the old cookie to a different host.
	$credentials->save( 'https://other.substack.com', '' );
	same( false, $credentials->has_token(), 'changing the publication URL clears the old cookie' );

	echo "\n" . ( $failures ? "{$failures} check(s) failed.\n" : "All checks passed.\n" );
} catch ( Throwable $exception ) {
	echo "FATAL: " . $exception->getMessage() . "\n" . $exception->getTraceAsString() . "\n";
	$failures = 1;
} finally {
	remove_filter( 'pre_http_request', $filter, 10 );

	foreach ( array_reverse( $created ) as $id ) {
		wp_clear_scheduled_hook( 'dfish_substack_process_post', array( $id ) );
		wp_clear_scheduled_hook( 'dfish_substack_verify_post', array( $id ) );

		if ( 'attachment' === get_post_type( $id ) ) {
			wp_delete_attachment( $id, true );
		} else {
			wp_delete_post( $id, true );
		}
	}

	if ( null === $old_options ) {
		delete_option( Options::OPTION );
	} else {
		update_option( Options::OPTION, $old_options, false );
	}

	if ( null === $old_credentials ) {
		delete_option( Credentials::OPTION );
	} else {
		update_option( Credentials::OPTION, $old_credentials, false );
	}

	if ( $temp_file && file_exists( $temp_file ) ) {
		unlink( $temp_file );
	}
}

exit( $failures ? 1 : 0 );