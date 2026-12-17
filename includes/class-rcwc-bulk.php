<?php
/**
 * Bulk send from a sheet: upload CSV or Excel (.xlsx), map columns, check (dry run: invalid numbers, duplicates,
 * balance), then send in chunks of 500 through the platform's bulk endpoints.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Bulk {

	const MAX_ROWS = 5000;
	const CHUNK    = 500;

	public static function init() {
		add_action( 'admin_post_rcwc_bulk_upload', array( __CLASS__, 'upload' ) );
		add_action( 'admin_post_rcwc_bulk_clear', array( __CLASS__, 'clear' ) );
		add_action( 'admin_post_rcwc_bulk_sample', array( __CLASS__, 'sample' ) );
		add_action( 'wp_ajax_rcwc_bulk_run', array( __CLASS__, 'run' ) );
	}

	private static function key() {
		return 'rcwc_bulk_' . get_current_user_id();
	}

	public static function data() {
		$d = get_transient( self::key() );
		return is_array( $d ) ? $d : null;
	}

	// ------------------------------------------------------------------ page

	public static function page() {
		if ( ! RCWC_Settings::is_connected() ) {
			RCWC_Admin::page_setup();
			return;
		}
		$data = self::data();
		RCWC_Admin::header( 'robocall-bulk', __( 'Bulk send', 'robo-call-pakistan' ), __( 'Call or SMS a list from Excel or Google Sheets: marketing campaigns, delivery updates, COD reminders.', 'robo-call-pakistan' ) );
		if ( ! $data ) {
			self::upload_form();
		} else {
			self::mapper( $data );
		}
		RCWC_Admin::footer();
	}

	private static function upload_form() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="rcwc-form">
			<input type="hidden" name="action" value="rcwc_bulk_upload">
			<?php wp_nonce_field( 'rcwc_bulk_upload' ); ?>
			<div class="rcwc-cols">
				<div class="rcwc-col rcwc-col--main">
					<section class="rcwc-card">
						<h3><span class="rcwc-num">1</span><?php esc_html_e( 'Upload your list', 'robo-call-pakistan' ); ?></h3>
						<label class="rcwc-drop" data-rcwc-drop>
							<input type="file" name="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" data-rcwc-file>
							<span class="rcwc-drop__icon" aria-hidden="true">⬆</span>
							<strong data-rcwc-filename><?php esc_html_e( 'Choose a CSV or Excel file', 'robo-call-pakistan' ); ?></strong>
							<span class="rcwc-muted"><?php /* translators: %s rows */ echo esc_html( sprintf( __( 'or drop it here · up to %s rows · first row = column names', 'robo-call-pakistan' ), number_format_i18n( self::MAX_ROWS ) ) ); ?></span>
						</label>
						<details class="rcwc-details">
							<summary><?php esc_html_e( 'Or paste rows', 'robo-call-pakistan' ); ?></summary>
							<label class="rcwc-field rcwc-field--wide"><span class="screen-reader-text"><?php esc_html_e( 'Pasted rows', 'robo-call-pakistan' ); ?></span>
								<textarea name="paste" rows="6" placeholder="phone,name,order_id,amount&#10;03001234567,Ali,1001,2500"></textarea>
								<small><?php esc_html_e( 'Copy cells from Excel or Google Sheets and paste here (tabs or commas).', 'robo-call-pakistan' ); ?></small></label>
						</details>
						<div class="rcwc-actions"><button type="submit" class="rcwc-btn rcwc-btn--primary"><?php esc_html_e( 'Continue', 'robo-call-pakistan' ); ?></button>
							<a class="rcwc-btn rcwc-btn--ghost" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_bulk_sample' ), 'rcwc_bulk_sample' ) ); ?>"><?php esc_html_e( 'Download sample sheet', 'robo-call-pakistan' ); ?></a></div>
					</section>
				</div>
				<aside class="rcwc-col rcwc-col--side">
					<section class="rcwc-card rcwc-card--soft">
						<h3><?php esc_html_e( 'How it works', 'robo-call-pakistan' ); ?></h3>
						<ol class="rcwc-ol">
							<li><?php esc_html_e( 'Upload a sheet with a phone column. Any other columns can fill your voice message or SMS.', 'robo-call-pakistan' ); ?></li>
							<li><?php esc_html_e( 'Choose call or SMS and map the columns.', 'robo-call-pakistan' ); ?></li>
							<li><?php esc_html_e( 'Check first: we flag invalid numbers and duplicates and confirm your balance. Nothing is sent.', 'robo-call-pakistan' ); ?></li>
							<li><?php esc_html_e( 'Send. Results appear in Activity and on the platform.', 'robo-call-pakistan' ); ?></li>
						</ol>
						<p class="rcwc-muted rcwc-small"><?php esc_html_e( 'Google Sheets: File → Download → CSV or Microsoft Excel.', 'robo-call-pakistan' ); ?></p>
					</section>
				</aside>
			</div>
		</form>
		<?php
	}

	private static function mapper( array $data ) {
		$b       = RCWC_API::bootstrap();
		$voices  = $b && ! empty( $b['voices'] ) ? $b['voices'] : array();
		$senders = $b && ! empty( $b['senders'] ) ? $b['senders'] : array();
		$tpls    = $b && ! empty( $b['sms_templates'] ) ? $b['sms_templates'] : array();
		$cols    = $data['headers'];
		$phone   = '';
		foreach ( $cols as $c ) {
			if ( preg_match( '/phone|mobile|number|contact|cell|whatsapp|موبائل/i', $c ) ) {
				$phone = $c;
				break;
			}
		}
		$cfg = array(
			'headers' => $cols,
			'slugs'   => array_map( array( __CLASS__, 'slug' ), $cols ),
			'count'   => count( $data['rows'] ),
			'chunk'   => self::CHUNK,
			'store'   => RCWC_Orders::store_name(),
		);
		?>
		<div class="rcwc-cols rcwc-bulk" data-bulk="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>">
			<div class="rcwc-col rcwc-col--main">
				<section class="rcwc-card">
					<div class="rcwc-card__head"><h3><span class="rcwc-num">1</span><?php echo esc_html( $data['name'] ); ?></h3>
						<a class="rcwc-btn rcwc-btn--sm rcwc-btn--ghost" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_bulk_clear' ), 'rcwc_bulk_clear' ) ); ?>"><?php esc_html_e( 'Use another file', 'robo-call-pakistan' ); ?></a></div>
					<p class="rcwc-muted"><?php /* translators: 1 rows 2 columns */ echo esc_html( sprintf( __( '%1$s rows · %2$s columns', 'robo-call-pakistan' ), number_format_i18n( count( $data['rows'] ) ), count( $cols ) ) ); ?><?php echo ! empty( $data['truncated'] ) ? ' · <strong>' . esc_html( sprintf( /* translators: %s */ __( 'only the first %s rows were kept', 'robo-call-pakistan' ), number_format_i18n( self::MAX_ROWS ) ) ) . '</strong>' : ''; ?></p>
					<div class="rcwc-tablewrap"><table class="rcwc-table rcwc-table--compact"><thead><tr><?php foreach ( $cols as $c ) : ?><th><?php echo esc_html( $c ); ?></th><?php endforeach; ?></tr></thead><tbody>
						<?php foreach ( array_slice( $data['rows'], 0, 4 ) as $row ) : ?>
							<tr><?php foreach ( $cols as $c ) : ?><td><?php echo esc_html( isset( $row[ $c ] ) ? $row[ $c ] : '' ); ?></td><?php endforeach; ?></tr>
						<?php endforeach; ?>
					</tbody></table></div>
				</section>

				<section class="rcwc-card rcwc-form">
					<h3><span class="rcwc-num">2</span><?php esc_html_e( 'What to send', 'robo-call-pakistan' ); ?></h3>
					<div class="rcwc-seg" role="radiogroup" aria-label="<?php esc_attr_e( 'Channel', 'robo-call-pakistan' ); ?>">
						<label><input type="radio" name="bulk_channel" value="call" checked data-rcwc-bulkchan> <span><?php esc_html_e( 'Voice call', 'robo-call-pakistan' ); ?></span></label>
						<label><input type="radio" name="bulk_channel" value="sms" data-rcwc-bulkchan> <span>SMS</span></label>
					</div>
					<div class="rcwc-fields rcwc-fields--2">
						<label class="rcwc-field"><span><?php esc_html_e( 'Phone column', 'robo-call-pakistan' ); ?></span>
							<select data-b="phone"><?php foreach ( $cols as $c ) : ?><option value="<?php echo esc_attr( $c ); ?>" <?php selected( $c, $phone ); ?>><?php echo esc_html( $c ); ?></option><?php endforeach; ?></select></label>
						<label class="rcwc-field"><span><?php esc_html_e( 'Reference column (optional)', 'robo-call-pakistan' ); ?></span>
							<select data-b="ref"><option value=""><?php esc_html_e( 'None', 'robo-call-pakistan' ); ?></option><?php foreach ( $cols as $c ) : ?><option value="<?php echo esc_attr( $c ); ?>" <?php selected( (bool) preg_match( '/order|ref|invoice/i', $c ) ); ?>><?php echo esc_html( $c ); ?></option><?php endforeach; ?></select>
							<small><?php esc_html_e( 'e.g. order number: shown in reports and stops the same order being called twice.', 'robo-call-pakistan' ); ?></small></label>
					</div>
					<div data-bulk-call>
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field"><span><?php esc_html_e( 'Voice message', 'robo-call-pakistan' ); ?></span>
								<select data-b="voice" data-rcwc-voice-bulk><option value=""><?php esc_html_e( 'Choose a voice…', 'robo-call-pakistan' ); ?></option>
									<?php foreach ( $voices as $v ) : ?><option value="<?php echo (int) $v['id']; ?>"><?php echo esc_html( $v['name'] . ' (' . ( 'marketing' === $v['purpose'] ? __( 'marketing', 'robo-call-pakistan' ) : __( 'transactional', 'robo-call-pakistan' ) ) . ')' ); ?></option><?php endforeach; ?></select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Retries if not answered', 'robo-call-pakistan' ); ?></span>
								<select data-b="retries"><option value=""><?php esc_html_e( 'Account default', 'robo-call-pakistan' ); ?></option><option value="0"><?php esc_html_e( 'No retries', 'robo-call-pakistan' ); ?></option><option value="1">1</option><option value="2">2</option><option value="3">3</option></select></label>
						</div>
						<div data-bulk-vars class="rcwc-maprows"></div>
					</div>
					<div data-bulk-sms hidden>
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field"><span><?php esc_html_e( 'Sender', 'robo-call-pakistan' ); ?></span>
								<select data-b="sender"><option value=""><?php esc_html_e( 'Choose a sender…', 'robo-call-pakistan' ); ?></option>
									<?php foreach ( $senders as $m ) : ?><option value="<?php echo esc_attr( $m['purpose'] . '|' . $m['mask'] ); ?>"><?php echo esc_html( $m['mask'] . ' (' . ( 'marketing' === $m['purpose'] ? __( 'marketing', 'robo-call-pakistan' ) : __( 'transactional', 'robo-call-pakistan' ) ) . ')' ); ?></option><?php endforeach; ?></select></label>
							<label class="rcwc-field" data-bulk-tpl hidden><span><?php esc_html_e( 'Approved template', 'robo-call-pakistan' ); ?></span>
								<select data-b="template"><option value=""><?php esc_html_e( 'Choose…', 'robo-call-pakistan' ); ?></option><?php foreach ( $tpls as $t ) : ?><option value="<?php echo esc_attr( $t['id'] ); ?>"><?php echo esc_html( $t['name'] ); ?></option><?php endforeach; ?></select></label>
						</div>
						<div data-bulk-tplvars class="rcwc-maprows" hidden></div>
						<label class="rcwc-field rcwc-field--wide" data-bulk-body><span><?php esc_html_e( 'Message', 'robo-call-pakistan' ); ?></span>
							<textarea data-b="body" rows="4" maxlength="1000" data-rcwc-counter placeholder="<?php esc_attr_e( 'Hi {{name}}, our sale is live! 20% off everything this weekend.', 'robo-call-pakistan' ); ?>"></textarea>
							<small><?php esc_html_e( 'Use column names as placeholders:', 'robo-call-pakistan' ); ?> <?php foreach ( $cfg['slugs'] as $sl ) : ?><button type="button" class="rcwc-chip rcwc-chip--btn" data-insert="{{<?php echo esc_attr( $sl ); ?>}}">{{<?php echo esc_html( $sl ); ?>}}</button> <?php endforeach; ?></small></label>
					</div>
				</section>
			</div>
			<aside class="rcwc-col rcwc-col--side">
				<section class="rcwc-card rcwc-sticky-side">
					<h3><span class="rcwc-num">3</span><?php esc_html_e( 'Check and send', 'robo-call-pakistan' ); ?></h3>
					<div data-bulk-result class="rcwc-bulkresult" aria-live="polite"><p class="rcwc-muted"><?php esc_html_e( 'Check first: nothing is sent and your balance is not touched.', 'robo-call-pakistan' ); ?></p></div>
					<div class="rcwc-progress" data-bulk-progress hidden><span></span></div>
					<button type="button" class="rcwc-btn rcwc-btn--block" data-bulk-go="dry"><?php esc_html_e( 'Check list', 'robo-call-pakistan' ); ?></button>
					<button type="button" class="rcwc-btn rcwc-btn--primary rcwc-btn--block" data-bulk-go="send" disabled><?php esc_html_e( 'Send now', 'robo-call-pakistan' ); ?></button>
				</section>
			</aside>
		</div>
		<?php
	}

	public static function slug( $h ) {
		$s = strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '_', (string) $h ), '_' ) );
		return '' === $s ? 'col' : $s;
	}

	// ------------------------------------------------------------------ upload & parse

	public static function upload() {
		if ( ! current_user_can( RCWC_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_bulk_upload' );
		$back  = admin_url( 'admin.php?page=robocall-bulk' );
		$table = null;
		$name  = __( 'Pasted list', 'robo-call-pakistan' );
		if ( ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$name = sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			$tmp  = $_FILES['file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( isset( $_FILES['file']['size'] ) && (int) $_FILES['file']['size'] > 10 * MB_IN_BYTES ) {
				RCWC_Connect::flash( 'error', __( 'The file is larger than 10 MB. Split it into smaller files.', 'robo-call-pakistan' ) );
				wp_safe_redirect( $back );
				exit;
			}
			if ( 'xlsx' === $ext ) {
				$table = self::read_xlsx( $tmp );
			} elseif ( in_array( $ext, array( 'csv', 'txt' ), true ) ) {
				$table = self::read_csv( file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			} else {
				RCWC_Connect::flash( 'error', __( 'Upload a .csv or .xlsx file. For .xls, save it as .xlsx or CSV first.', 'robo-call-pakistan' ) );
				wp_safe_redirect( $back );
				exit;
			}
		} elseif ( ! empty( $_POST['paste'] ) ) {
			$table = self::read_csv( sanitize_textarea_field( wp_unslash( $_POST['paste'] ) ) );
		}
		if ( ! $table || count( $table ) < 2 ) {
			RCWC_Connect::flash( 'error', __( 'We could not read any rows. Make sure the first row has column names and there is at least one row below it.', 'robo-call-pakistan' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$headers = array();
		foreach ( array_shift( $table ) as $i => $h ) {
			$h = trim( wp_strip_all_tags( (string) $h ) );
			$h = '' === $h ? 'Column ' . ( $i + 1 ) : mb_substr( $h, 0, 40 );
			while ( in_array( $h, $headers, true ) ) {
				$h .= '_' . ( $i + 1 );
			}
			$headers[] = $h;
		}
		$rows      = array();
		$truncated = false;
		foreach ( $table as $r ) {
			if ( ! array_filter( $r, 'strlen' ) ) {
				continue;
			}
			if ( count( $rows ) >= self::MAX_ROWS ) {
				$truncated = true;
				break;
			}
			$row = array();
			foreach ( $headers as $i => $h ) {
				$row[ $h ] = isset( $r[ $i ] ) ? mb_substr( trim( wp_strip_all_tags( (string) $r[ $i ] ) ), 0, 200 ) : '';
			}
			$rows[] = $row;
		}
		set_transient(
			self::key(),
			array(
				'name'      => $name,
				'headers'   => $headers,
				'rows'      => $rows,
				'truncated' => $truncated,
				'job'       => strtolower( wp_generate_password( 10, false, false ) ),
			),
			6 * HOUR_IN_SECONDS
		);
		wp_safe_redirect( $back );
		exit;
	}

	/** CSV or pasted text (tab, comma or semicolon separated), with or without a UTF-8 BOM. */
	public static function read_csv( $text ) {
		$text = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}
		$first = strtok( $text, "\n" );
		$delim = ',';
		foreach ( array( "\t", ';', ',' ) as $d ) {
			if ( substr_count( (string) $first, $d ) > 0 ) {
				$delim = $d;
				break;
			}
		}
		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $fh, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $fh );
		$out = array();
		while ( ( $row = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) !== false ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			if ( null === $row || array( null ) === $row ) {
				continue;
			}
			$out[] = $row;
			if ( count( $out ) > self::MAX_ROWS + 1 ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $out;
	}

	/** Minimal .xlsx reader (first sheet, values only). Numbers that Excel shows in E-notation are expanded. */
	public static function read_xlsx( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return null;
		}
		// a real sheet of 5,000 rows is a few MB; refuse "zip bombs" that expand to hundreds of MB
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$st = $zip->statIndex( $i );
			if ( $st && (int) $st['size'] > 40 * MB_IN_BYTES ) {
				$zip->close();
				return null;
			}
		}
		$shared = array();
		$ss     = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( $ss ) {
			$x = self::xml( $ss );
			if ( $x ) {
				foreach ( $x->si as $si ) {
					if ( isset( $si->t ) ) {
						$shared[] = (string) $si->t;
					} else {
						$t = '';
						foreach ( $si->r as $run ) {
							$t .= (string) $run->t;
						}
						$shared[] = $t;
					}
				}
			}
		}
		$sheet_path = 'xl/worksheets/sheet1.xml';
		$wb         = $zip->getFromName( 'xl/workbook.xml' );
		$rels       = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );
		if ( $wb && $rels ) {
			$wbx = self::xml( $wb );
			$rx  = self::xml( $rels );
			if ( $wbx && $rx && isset( $wbx->sheets->sheet[0] ) ) {
				$attrs = $wbx->sheets->sheet[0]->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' );
				$rid   = (string) $attrs['id'];
				foreach ( $rx->Relationship as $rel ) {
					if ( (string) $rel['Id'] === $rid ) {
						$target     = ltrim( (string) $rel['Target'], '/' );
						$sheet_path = 0 === strpos( $target, 'xl/' ) ? $target : 'xl/' . $target;
					}
				}
			}
		}
		$xml = $zip->getFromName( $sheet_path );
		$zip->close();
		$sx = $xml ? self::xml( $xml ) : null;
		if ( ! $sx || ! isset( $sx->sheetData ) ) {
			return null;
		}
		$out = array();
		foreach ( $sx->sheetData->row as $row ) {
			$cells = array();
			foreach ( $row->c as $c ) {
				$ref = (string) $c['r'];
				$col = self::col_index( preg_replace( '/\d+/', '', $ref ) );
				$t   = (string) $c['t'];
				if ( 's' === $t ) {
					$v = isset( $shared[ (int) $c->v ] ) ? $shared[ (int) $c->v ] : '';
				} elseif ( 'inlineStr' === $t ) {
					$v = (string) $c->is->t;
				} else {
					$v = (string) $c->v;
					if ( preg_match( '/^-?\d+(\.\d+)?E\+?\d+$/i', $v ) ) {
						$v = sprintf( '%.0f', (float) $v );
					} elseif ( preg_match( '/^\d+\.0+$/', $v ) ) {
						$v = (string) (int) $v;
					}
				}
				$cells[ $col ] = $v;
			}
			if ( $cells ) {
				$max  = max( array_keys( $cells ) );
				$line = array();
				for ( $i = 0; $i <= $max; $i++ ) {
					$line[] = isset( $cells[ $i ] ) ? $cells[ $i ] : '';
				}
				$out[] = $line;
			}
			if ( count( $out ) > self::MAX_ROWS + 1 ) {
				break;
			}
		}
		return $out;
	}

	private static function xml( $s ) {
		$prev = libxml_use_internal_errors( true );
		$x    = simplexml_load_string( $s, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		return $x ? $x : null;
	}

	private static function col_index( $letters ) {
		$n = 0;
		foreach ( str_split( strtoupper( $letters ) ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}
		return max( 0, $n - 1 );
	}

	public static function clear() {
		if ( ! current_user_can( RCWC_Admin::CAP ) ) {
			wp_die();
		}
		check_admin_referer( 'rcwc_bulk_clear' );
		delete_transient( self::key() );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-bulk' ) );
		exit;
	}

	public static function sample() {
		if ( ! current_user_can( RCWC_Admin::CAP ) ) {
			wp_die();
		}
		check_admin_referer( 'rcwc_bulk_sample' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="robocall-bulk-sample.csv"' );
		echo "\xEF\xBB\xBF" . "phone,name,order_id,amount,city\n03001234567,Ali,1001,2500,Karachi\n03211234567,Sara,1002,1800,Lahore\n"; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	// ------------------------------------------------------------------ run (AJAX, one chunk per request)

	/**
	 * Whitelist and type-check the bulk-send settings posted from the bulk screen.
	 * Only known keys survive; every value is cleaned to its expected type before use.
	 *
	 * @param mixed $in Posted cfg[] fields (already unslashed and sanitized).
	 * @return array
	 */
	public static function sanitize_cfg( $in ) {
		$in   = is_array( $in ) ? $in : array();
		$text = function ( $key, $max = 100 ) use ( $in ) {
			return isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? mb_substr( sanitize_text_field( (string) $in[ $key ] ), 0, $max ) : '';
		};
		$map = function ( $key ) use ( $in ) {
			$out = array();
			if ( empty( $in[ $key ] ) || ! is_array( $in[ $key ] ) ) {
				return $out;
			}
			foreach ( array_slice( $in[ $key ], 0, 50, true ) as $name => $spec ) {
				$name = preg_replace( '/[^A-Za-z0-9_.]/', '', (string) $name );
				if ( '' === $name || ! is_array( $spec ) ) {
					continue;
				}
				$out[ mb_substr( $name, 0, 40 ) ] = array(
					'col'  => isset( $spec['col'] ) && is_scalar( $spec['col'] ) ? mb_substr( sanitize_text_field( (string) $spec['col'] ), 0, 60 ) : '',
					'text' => isset( $spec['text'] ) && is_scalar( $spec['text'] ) ? mb_substr( sanitize_text_field( (string) $spec['text'] ), 0, 100 ) : '',
				);
			}
			return $out;
		};
		$retries = isset( $in['retries'] ) && is_scalar( $in['retries'] ) && '' !== (string) $in['retries'] ? max( 0, min( 3, absint( $in['retries'] ) ) ) : null;
		return array(
			'channel'  => isset( $in['channel'] ) && 'sms' === $in['channel'] ? 'sms' : 'call',
			'phone'    => $text( 'phone', 60 ),
			'ref'      => $text( 'ref', 60 ),
			'voice'    => isset( $in['voice'] ) && is_scalar( $in['voice'] ) ? absint( $in['voice'] ) : 0,
			'retries'  => $retries,
			'vars'     => $map( 'vars' ),
			'sender'   => $text( 'sender', 80 ),
			'template' => $text( 'template', 40 ),
			'tplvars'  => $map( 'tplvars' ),
			'body'     => isset( $in['body'] ) && is_scalar( $in['body'] ) ? mb_substr( sanitize_textarea_field( (string) $in['body'] ), 0, 1000 ) : '',
		);
	}

	/** True when purpose|mask is one of the senders approved on the connected account. */
	public static function sender_allowed( $purpose, $mask ) {
		if ( ! in_array( $purpose, array( 'transactional', 'marketing' ), true ) || '' === $mask ) {
			return false;
		}
		$b = RCWC_API::bootstrap();
		foreach ( ( $b && ! empty( $b['senders'] ) ) ? $b['senders'] : array() as $m ) {
			if ( isset( $m['purpose'], $m['mask'] ) && $m['purpose'] === $purpose && (string) $m['mask'] === $mask ) {
				return true;
			}
		}
		return false;
	}

	public static function run() {
		check_ajax_referer( 'rcwc_ajax', 'nonce' );
		if ( ! current_user_can( RCWC_Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'robo-call-pakistan' ) ), 403 );
		}
		$data = self::data();
		if ( ! $data ) {
			wp_send_json_error( array( 'message' => __( 'The list expired. Upload it again.', 'robo-call-pakistan' ) ), 410 );
		}
		// Settings arrive as form fields cfg[...]: every value is sanitized here, then sanitize_cfg() whitelists the keys and types.
		$in    = isset( $_POST['cfg'] ) && is_array( $_POST['cfg'] ) ? map_deep( wp_unslash( $_POST['cfg'] ), 'sanitize_text_field' ) : array();
		$in['body'] = isset( $_POST['cfg']['body'] ) && is_string( $_POST['cfg']['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['cfg']['body'] ) ) : ''; // keeps line breaks
		$cfg   = self::sanitize_cfg( $in );
		$mode  = isset( $_POST['mode'] ) && 'send' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'send' : 'dry';
		$chunk = isset( $_POST['chunk'] ) ? absint( $_POST['chunk'] ) : 0;
		$rows  = array_slice( $data['rows'], $chunk * self::CHUNK, self::CHUNK );
		if ( ! $rows ) {
			wp_send_json_error( array( 'message' => __( 'No rows in this part.', 'robo-call-pakistan' ) ), 400 );
		}
		$phone_col = in_array( $cfg['phone'], $data['headers'], true ) ? $cfg['phone'] : '';
		$ref_col   = '' !== $cfg['ref'] && in_array( $cfg['ref'], $data['headers'], true ) ? $cfg['ref'] : '';
		if ( '' === $phone_col ) {
			wp_send_json_error( array( 'message' => __( 'Choose the phone column.', 'robo-call-pakistan' ) ), 422 );
		}
		$colval = function ( array $row, $spec ) use ( $data ) {
			if ( ! is_array( $spec ) ) {
				return '';
			}
			if ( isset( $spec['col'] ) && '' !== $spec['col'] && in_array( $spec['col'], $data['headers'], true ) ) {
				return mb_substr( sanitize_text_field( (string) $row[ $spec['col'] ] ), 0, 100 );
			}
			return isset( $spec['text'] ) ? $spec['text'] : '';
		};
		// dry runs get their own key so they never replay into the real send
		$idem = 'wcbulk:' . substr( md5( home_url() ), 0, 8 ) . ':' . $data['job'] . ':' . md5( wp_json_encode( $cfg ) ) . ':' . $chunk . ( 'dry' === $mode ? ':dry:' . time() : '' );
		$channel = $cfg['channel'];

		if ( 'call' === $channel ) {
			$voice = RCWC_Automations::voice( $cfg['voice'] );
			if ( ! $voice ) {
				wp_send_json_error( array( 'message' => __( 'Choose a voice message.', 'robo-call-pakistan' ) ), 422 );
			}
			$items = array();
			foreach ( $rows as $row ) {
				$vars = array();
				foreach ( $cfg['vars'] as $name => $spec ) {
					$v = $colval( $row, $spec );
					if ( '' !== $v ) {
						$vars[ $name ] = $v;
					}
				}
				$item = array( 'number' => sanitize_text_field( (string) $row[ $phone_col ] ), 'variables' => $vars );
				if ( $ref_col && '' !== $row[ $ref_col ] ) {
					$item['reference'] = mb_substr( sanitize_text_field( (string) $row[ $ref_col ] ), 0, 100 );
				}
				$items[] = $item;
			}
			$body = array(
				'voice_id'     => (int) $voice['id'],
				'skip_invalid' => true,
				'dry_run'      => 'dry' === $mode,
				'calls'        => $items,
			);
			if ( null !== $cfg['retries'] ) {
				$body['retries'] = $cfg['retries'];
			}
			$r = RCWC_API::post( '/calls/bulk', $body, $idem );
		} else {
			$sender = $cfg['sender'];
			if ( false === strpos( $sender, '|' ) ) {
				wp_send_json_error( array( 'message' => __( 'Choose a sender.', 'robo-call-pakistan' ) ), 422 );
			}
			list( $purpose, $mask ) = explode( '|', $sender, 2 );
			if ( ! self::sender_allowed( $purpose, $mask ) ) {
				wp_send_json_error( array( 'message' => __( 'Choose a sender.', 'robo-call-pakistan' ) ), 422 );
			}
			if ( 'transactional' === $purpose ) {
				$tpl = RCWC_Automations::sms_template( $cfg['template'] );
				if ( ! $tpl ) {
					wp_send_json_error( array( 'message' => __( 'Choose an approved template.', 'robo-call-pakistan' ) ), 422 );
				}
				$message = $tpl['body'];
				$vmap    = $cfg['tplvars'];
			} else {
				$message = $cfg['body'];
				if ( '' === trim( $message ) ) {
					wp_send_json_error( array( 'message' => __( 'Write the message.', 'robo-call-pakistan' ) ), 422 );
				}
				$vmap = array();
				foreach ( $data['headers'] as $h ) {
					$vmap[ self::slug( $h ) ] = array( 'col' => $h );
				}
			}
			$items = array();
			foreach ( $rows as $row ) {
				$vars = array();
				foreach ( $vmap as $name => $spec ) {
					if ( false !== strpos( $message, $name ) ) {
						$vars[ $name ] = $colval( $row, $spec );
					}
				}
				$item = array( 'to' => sanitize_text_field( (string) $row[ $phone_col ] ), 'variables' => $vars );
				if ( $ref_col && '' !== $row[ $ref_col ] ) {
					$item['reference'] = mb_substr( sanitize_text_field( (string) $row[ $ref_col ] ), 0, 100 );
				}
				$items[] = $item;
			}
			$r = RCWC_API::post(
				'/sms/bulk',
				array(
					'mask'         => $mask,
					'type'         => $purpose,
					'message'      => $message,
					'skip_invalid' => true,
					'dry_run'      => 'dry' === $mode,
					'messages'     => $items,
				),
				$idem
			);
		}
		if ( ! $r['ok'] ) {
			$extra = is_array( $r['data'] ) && isset( $r['data']['error']['available'] ) ? (int) $r['data']['error']['available'] : null;
			wp_send_json_error(
				array(
					'message'   => $r['error'],
					'code'      => $r['code'],
					'available' => $extra,
				),
				$r['status'] ? $r['status'] : 502
			);
		}
		$d      = $r['data'];
		$list   = array();
		$replay = 0; // the same chunk sent again: the service returns the original calls instead of placing new ones
		if ( 'send' === $mode ) {
			$list = 'call' === $channel ? ( isset( $d['calls'] ) ? $d['calls'] : array() ) : ( isset( $d['messages'] ) ? $d['messages'] : array() );
			foreach ( $list as $it ) {
				if ( ! empty( $it['id'] ) && RCWC_Log::by_platform_id( $it['id'] ) ) {
					++$replay;
				} elseif ( ! empty( $it['id'] ) ) {
					RCWC_Log::add(
						array(
							'channel'     => $channel,
							'source'      => 'bulk',
							'phone'       => isset( $it['number'] ) ? $it['number'] : '',
							'platform_id' => $it['id'],
							'batch_id'    => isset( $d['batch_id'] ) ? $d['batch_id'] : null,
							'trigger_status' => 'call' === $channel ? 'bulk:voice:' . (int) $cfg['voice'] : 'bulk',
							'status'      => isset( $it['status'] ) ? sanitize_key( $it['status'] ) : 'queued',
						)
					);
				}
			}
		}
		$offset = $chunk * self::CHUNK;
		$errors = array();
		foreach ( (array) ( isset( $d['errors'] ) ? $d['errors'] : array() ) as $e ) {
			$errors[] = array(
				'row'    => $offset + (int) $e['index'] + 2, // sheet row (1 = header)
				'number' => isset( $e['number'] ) ? $e['number'] : '',
				'error'  => isset( $e['error'] ) ? $e['error'] : '',
			);
		}
		wp_send_json_success(
			array(
				'accepted'   => max( 0, ( isset( $d['accepted'] ) ? (int) $d['accepted'] : 0 ) - $replay ),
				'duplicates' => ( isset( $d['duplicates'] ) ? (int) $d['duplicates'] : 0 ) + $replay,
				'skipped'    => isset( $d['skipped'] ) ? (int) $d['skipped'] : 0,
				'units'      => isset( $d['units_reserved'] ) && ! ( $replay && count( $list ) === $replay ) ? (int) $d['units_reserved'] : 0,
				'available'  => isset( $d['available'] ) ? (int) $d['available'] : null,
				'sufficient' => isset( $d['sufficient'] ) ? (bool) $d['sufficient'] : null,
				'batch_id'   => isset( $d['batch_id'] ) ? $d['batch_id'] : null,
				'errors'     => array_slice( $errors, 0, 100 ),
				'chunks'     => (int) ceil( count( $data['rows'] ) / self::CHUNK ),
			)
		);
	}
}
