<?php
declare( strict_types=1 );

namespace EditorialAssistant\Settings;

use EditorialAssistant\StyleGuide\Repository as StyleGuideRepository;

/**
 * Settings > Editorial Assistant — admin form for the publication style guide.
 *
 * Deliberately bare-bones in iteration 1: two textareas (banned terms, principles)
 * and a few number/select fields. No JS, no React, no fancy block-editor UI.
 * Editors can edit the guide; that's all this screen needs to do.
 *
 * Iteration 2+: replace with a proper DataForm UI mounted in WP Admin React,
 * and back the storage with wp_guideline posts so non-admin editors can
 * collaborate on the guide.
 */
final class StyleGuideAdmin {

	private const PAGE_SLUG = 'editorial-assistant';
	private const NONCE     = 'editorial_assistant_save_guide';

	public function register(): void {
		add_options_page(
			__( 'Editorial Assistant', 'editorial-assistant' ),
			__( 'Editorial Assistant', 'editorial-assistant' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$repo = new StyleGuideRepository();

		if ( ! empty( $_POST['editorial_assistant_submit'] ) ) {
			check_admin_referer( self::NONCE );
			$this->handle_save( $repo );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Style guide saved.', 'editorial-assistant' ) . '</p></div>';
		}

		$guide = $repo->get();

		$banned_lines = implode(
			"\n",
			array_map(
				static fn( $row ) => $row['term'] . '|' . $row['replacement'] . '|' . $row['severity'],
				$guide['rules']['banned_terms']
			)
		);

		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Editorial Assistant — Style Guide', 'editorial-assistant' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'These rules and principles are sent to the AI assistant on every headline suggestion. Keep principles concise — every word becomes a token.', 'editorial-assistant' ); ?>
			</p>

			<form method="post" action="">
				<?php wp_nonce_field( self::NONCE ); ?>

				<h2><?php esc_html_e( 'Headline constraints', 'editorial-assistant' ); ?></h2>
				<table class="form-table" role="presentation">
					<tbody>
					<tr>
						<th scope="row"><label for="title_min"><?php esc_html_e( 'Min headline length', 'editorial-assistant' ); ?></label></th>
						<td><input type="number" id="title_min" name="title_min" min="5" max="200" value="<?php echo esc_attr( (string) $guide['rules']['title']['min_chars'] ); ?>"> <?php esc_html_e( 'characters', 'editorial-assistant' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="title_max"><?php esc_html_e( 'Max headline length', 'editorial-assistant' ); ?></label></th>
						<td><input type="number" id="title_max" name="title_max" min="10" max="200" value="<?php echo esc_attr( (string) $guide['rules']['title']['max_chars'] ); ?>"> <?php esc_html_e( 'characters', 'editorial-assistant' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="title_case"><?php esc_html_e( 'Headline case', 'editorial-assistant' ); ?></label></th>
						<td>
							<select id="title_case" name="title_case">
								<option value="sentence" <?php selected( $guide['rules']['title']['case'], 'sentence' ); ?>><?php esc_html_e( 'Sentence case', 'editorial-assistant' ); ?></option>
								<option value="title" <?php selected( $guide['rules']['title']['case'], 'title' ); ?>><?php esc_html_e( 'Title case', 'editorial-assistant' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dek_max"><?php esc_html_e( 'Max dek length', 'editorial-assistant' ); ?></label></th>
						<td><input type="number" id="dek_max" name="dek_max" min="40" max="400" value="<?php echo esc_attr( (string) $guide['rules']['dek']['max_chars'] ); ?>"> <?php esc_html_e( 'characters', 'editorial-assistant' ); ?></td>
					</tr>
					</tbody>
				</table>

				<h2><?php esc_html_e( 'Banned terms', 'editorial-assistant' ); ?></h2>
				<p class="description"><?php esc_html_e( 'One per line. Format: term|replacement|severity (error or warning). Example: utilize|use|error', 'editorial-assistant' ); ?></p>
				<textarea name="banned_terms" rows="6" class="large-text code"><?php echo esc_textarea( $banned_lines ); ?></textarea>

				<h2><?php esc_html_e( 'Principles', 'editorial-assistant' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Prose guidance the model uses to interpret your voice. Keep this under ~500 tokens.', 'editorial-assistant' ); ?></p>
				<textarea name="principles" rows="6" class="large-text"><?php echo esc_textarea( $guide['principles'] ); ?></textarea>

				<p class="submit">
					<button type="submit" name="editorial_assistant_submit" class="button button-primary"><?php esc_html_e( 'Save style guide', 'editorial-assistant' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	private function handle_save( StyleGuideRepository $repo ): void {
		$banned_raw = isset( $_POST['banned_terms'] ) ? wp_unslash( (string) $_POST['banned_terms'] ) : '';
		$banned     = array();
		foreach ( preg_split( '/\r?\n/', $banned_raw ) ?: array() as $line ) {
			$line = trim( $line );
			if ( $line === '' ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '|', $line ) );
			if ( $parts[0] === '' ) {
				continue;
			}
			$banned[] = array(
				'term'        => sanitize_text_field( $parts[0] ),
				'replacement' => sanitize_text_field( $parts[1] ?? '' ),
				'severity'    => in_array( $parts[2] ?? '', array( 'error', 'warning' ), true ) ? $parts[2] : 'warning',
			);
		}

		$data = array(
			'rules'      => array(
				'banned_terms' => $banned,
				'title' => array(
					'min_chars' => isset( $_POST['title_min'] ) ? max( 5, (int) $_POST['title_min'] ) : 20,
					'max_chars' => isset( $_POST['title_max'] ) ? max( 10, (int) $_POST['title_max'] ) : 70,
					'case'      => isset( $_POST['title_case'] ) && in_array( $_POST['title_case'], array( 'sentence', 'title' ), true ) ? sanitize_text_field( wp_unslash( (string) $_POST['title_case'] ) ) : 'sentence',
				),
				'dek'   => array(
					'max_chars' => isset( $_POST['dek_max'] ) ? max( 40, (int) $_POST['dek_max'] ) : 160,
				),
			),
			'principles' => isset( $_POST['principles'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['principles'] ) ) : '',
		);

		$repo->save( $data );
	}
}
