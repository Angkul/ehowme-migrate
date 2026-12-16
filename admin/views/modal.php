<?php
/**
 * Progress / confirm dialog shared by all pages.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="emg-modal" class="emg-modal" hidden>
	<div class="emg-modal-box" role="dialog" aria-modal="true" aria-labelledby="emg-modal-title">
		<h2 id="emg-modal-title"></h2>
		<div class="emg-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
		<p id="emg-modal-text" class="emg-modal-text" aria-live="polite"></p>
		<div id="emg-modal-body"></div>
		<div class="emg-modal-actions" id="emg-modal-actions"></div>
	</div>
</div>
