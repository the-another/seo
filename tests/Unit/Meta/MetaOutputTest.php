<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Meta;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Meta\CurrentContext;
use TheAnother\Plugin\SEO\Meta\MetaOutput;
use TheAnother\Plugin\SEO\Meta\TemplateResolver;

#[CoversClass( MetaOutput::class )]
#[CoversClass( CurrentContext::class )]
class MetaOutputTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $context;
	private MetaOutput $output;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_query_var' )->justReturn( 0 );

		$this->context = Mockery::mock( CurrentContext::class );
		$this->output  = new MetaOutput( $this->context, new TemplateResolver() );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Helper: a resolved context for a product with optional row overrides.
	 */
	private function product_context( ?array $row, array $vars = array() ): array {
		return array(
			'object_type'    => 'post',
			'object_subtype' => 'product',
			'object_id'      => 88123,
			'row'            => $row,
			'vars'           => array_merge(
				array(
					'title'    => 'Vintage Watch',
					'sitename' => 'Acme Auctions',
					'sep'      => '–',
					'excerpt'  => 'A rare vintage watch.',
				),
				$vars
			),
			'permalink'      => 'https://example.com/product/vintage-watch/',
			'title_template'       => '%%title%% %%sep%% %%sitename%%',
			'description_template' => '%%excerpt%%',
		);
	}

	public function test_title_uses_row_override_when_set(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn(
			$this->product_context( array( 'title' => 'Hand-tuned Title', 'description' => null ) )
		);

		$this->assertSame( 'Hand-tuned Title', $this->output->filter_document_title( 'WP Default' ) );
	}

	public function test_title_resolves_template_when_no_override(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn( $this->product_context( null ) );

		$this->assertSame( 'Vintage Watch – Acme Auctions', $this->output->filter_document_title( 'WP Default' ) );
	}

	public function test_title_passes_through_when_context_unmanaged(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn( null );

		$this->assertSame( 'WP Default', $this->output->filter_document_title( 'WP Default' ) );
	}

	public function test_title_is_escaped(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn(
			$this->product_context( array( 'title' => 'A <b>bold</b> & risky title', 'description' => null ) )
		);

		$result = $this->output->filter_document_title( 'WP Default' );

		// Verify that HTML entities are escaped.
		$this->assertStringContainsString( '&lt;b&gt;', $result );
		$this->assertStringContainsString( '&lt;/b&gt;', $result );
		$this->assertStringContainsString( '&amp;', $result );
		// Raw angle brackets should be escaped, not present as-is.
		$this->assertStringNotContainsString( '<b>', $result );
		$this->assertStringNotContainsString( '</b>', $result );
	}

	public function test_head_tags_print_description_canonical_from_live_permalink(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn( $this->product_context( null ) );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();

		ob_start();
		$this->output->print_head_tags();
		$html = ob_get_clean();

		$this->assertStringContainsString( '<meta name="description" content="A rare vintage watch." />', $html );
		$this->assertStringContainsString( '<link rel="canonical" href="https://example.com/product/vintage-watch/" />', $html );
		$this->assertStringNotContainsString( 'robots', $html );
	}

	public function test_head_tags_use_canonical_override_and_robots_flags(): void {
		$row = array(
			'title'            => null,
			'description'      => null,
			'canonical_url'    => 'https://example.com/preferred/',
			'robots_noindex'   => '1',
			'robots_nofollow'  => '1',
			'robots_noarchive' => null,
		);
		$this->context->shouldReceive( 'resolve' )->andReturn( $this->product_context( $row ) );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();

		ob_start();
		$this->output->print_head_tags();
		$html = ob_get_clean();

		$this->assertStringContainsString( '<link rel="canonical" href="https://example.com/preferred/" />', $html );
		$this->assertStringContainsString( '<meta name="robots" content="noindex, nofollow" />', $html );
	}

	public function test_head_tags_print_nothing_when_context_unmanaged(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn( null );

		ob_start();
		$this->output->print_head_tags();

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_description_override_wins_over_template(): void {
		$this->context->shouldReceive( 'resolve' )->andReturn(
			$this->product_context( array( 'title' => null, 'description' => 'Hand-written description.' ) )
		);
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();

		ob_start();
		$this->output->print_head_tags();

		$this->assertStringContainsString( 'content="Hand-written description."', ob_get_clean() );
	}

	/**
	 * Print the head tags for a context and return the output.
	 */
	private function head_for( array $ctx ): string {
		$this->context->shouldReceive( 'resolve' )->andReturn( $ctx );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();

		ob_start();
		$this->output->print_head_tags();

		return (string) ob_get_clean();
	}

	public function test_each_page_of_a_listing_names_itself(): void {
		Functions\when( 'get_query_var' )->justReturn( 2 );
		Functions\when( 'trailingslashit' )->alias( static fn( $url ) => rtrim( $url, '/' ) . '/' );
		Functions\when( 'user_trailingslashit' )->alias( static fn( $url ) => rtrim( $url, '/' ) . '/' );
		$GLOBALS['wp_rewrite'] = new class() {
			public string $pagination_base = 'page';

			public function using_permalinks(): bool {
				return true;
			}
		};

		$term = array(
			'object_type'    => 'term',
			'object_subtype' => 'aucteeno-category',
			'object_id'      => 7,
			'row'            => null,
			'permalink'      => 'https://example.com/c/coins/',
		);

		$this->assertSame( 'https://example.com/c/coins/page/2/', $this->output->resolve_canonical( $term ) );

		// A hand-set canonical stays as written.
		$term['object_id'] = 8;
		$term['row']       = array( 'canonical_url' => 'https://example.com/chosen/' );
		$this->assertSame( 'https://example.com/chosen/', $this->output->resolve_canonical( $term ) );

		// A custom page may borrow another listing's address: not paged.
		$custom = array_merge( $term, array( 'object_type' => 'custom_page', 'row' => null ) );
		$this->assertSame( 'https://example.com/c/coins/', $this->output->resolve_canonical( $custom ) );

		// A permalink with a query takes the page as a query argument.
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => "{$url}&{$key}={$value}" );
		$query = array_merge( $term, array( 'object_id' => 9, 'row' => null, 'permalink' => 'https://example.com/?tax=coins' ) );
		$this->assertSame( 'https://example.com/?tax=coins&paged=2', $this->output->resolve_canonical( $query ) );

		// A single post's page splits are not listing pages.
		$this->assertSame(
			'https://example.com/product/vintage-watch/',
			$this->output->resolve_canonical( $this->product_context( null ) )
		);

		unset( $GLOBALS['wp_rewrite'] );
	}

	public function test_canonical_filter_can_point_at_another_domain(): void {
		$received = array();
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value, ...$args ) use ( &$received ) {
				if ( 'taseo_canonical_url' === $hook ) {
					$received = array( $value, $args[0]['object_id'] ?? null );

					return 'https://home.example/product/vintage-watch/';
				}

				return $value;
			}
		);

		$head = $this->head_for( $this->product_context( null ) );

		$this->assertStringContainsString( '<link rel="canonical" href="https://home.example/product/vintage-watch/" />', $head );
		$this->assertSame( array( 'https://example.com/product/vintage-watch/', 88123 ), $received );
	}

	public function test_canonical_filter_receives_the_admin_override(): void {
		$received = null;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$received ) {
				if ( 'taseo_canonical_url' === $hook ) {
					$received = $value;
				}

				return $value;
			}
		);

		$head = $this->head_for( $this->product_context( array( 'canonical_url' => 'https://example.com/hand-set/' ) ) );

		$this->assertSame( 'https://example.com/hand-set/', $received );
		$this->assertStringContainsString( 'href="https://example.com/hand-set/"', $head );
	}

	public function test_a_bad_canonical_filter_result_keeps_the_unfiltered_url(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'taseo_canonical_url' === $hook ? array( 'nope' ) : $value
		);

		$this->assertStringContainsString(
			'href="https://example.com/product/vintage-watch/"',
			$this->head_for( $this->product_context( null ) )
		);
	}

	public function test_canonical_is_resolved_once_per_request(): void {
		$calls = 0;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$calls ) {
				if ( 'taseo_canonical_url' === $hook ) {
					++$calls;
				}

				return $value;
			}
		);
		$ctx = $this->product_context( null );

		$this->output->resolve_canonical( $ctx );
		$this->output->resolve_canonical( $ctx );

		$this->assertSame( 1, $calls );
	}

	public function test_a_different_context_gets_its_own_canonical(): void {
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
		$first           = $this->product_context( null );
		$second          = $this->product_context( null );
		$second['object_id'] = 99;
		$second['permalink'] = 'https://example.com/product/other/';

		$this->assertSame( 'https://example.com/product/vintage-watch/', $this->output->resolve_canonical( $first ) );
		$this->assertSame( 'https://example.com/product/other/', $this->output->resolve_canonical( $second ) );
	}

	public function test_a_nofollow_search_page_never_also_says_follow(): void {
		$ctx                   = $this->product_context( array( 'robots_nofollow' => 1 ) );
		$ctx['object_type']    = 'system_page';
		$ctx['object_subtype'] = 'search';
		$ctx['permalink']      = '';

		$this->assertStringContainsString( '<meta name="robots" content="nofollow, noindex" />', $this->head_for( $ctx ) );
	}

	public function test_search_results_are_noindex_follow(): void {
		$ctx                   = $this->product_context( null );
		$ctx['object_type']    = 'system_page';
		$ctx['object_subtype'] = 'search';
		$ctx['permalink']      = '';

		$this->assertStringContainsString( '<meta name="robots" content="noindex, follow" />', $this->head_for( $ctx ) );
	}

	public function test_robots_filter_adds_and_drops_unknown_directives(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'taseo_robots' === $hook
				? array_merge( $value, array( 'NoIndex', 'max-image-preview:large', '"><script>', 'noindex' ) )
				: $value
		);

		$this->assertStringContainsString(
			'<meta name="robots" content="noindex, max-image-preview:large" />',
			$this->head_for( $this->product_context( null ) )
		);
	}

	public function test_robots_filter_can_remove_every_directive(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'taseo_robots' === $hook ? array() : $value
		);

		$this->assertStringNotContainsString(
			'name="robots"',
			$this->head_for( $this->product_context( array( 'robots_noindex' => 1 ) ) )
		);
	}
}
