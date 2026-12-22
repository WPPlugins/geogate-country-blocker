jQuery(document).ready(function($) {
	// Add new select box when "Add Country" is clicked.
	$('#geogate_add_country').on('click', function(){
		var $clone = $('#geogate_country_selector_container .geogate_country_selector:first').clone();
		$clone.find('select').val('');
		$('#geogate_country_selector_container').append($clone);
	});

	// Remove a select box when its remove button is clicked. This works in
	// both country lists: the row is removed from whichever list it is in,
	// and the last remaining row of a list is never removed.
	$(document).on('click', '.geogate_remove_country', function(){
		var $row = $(this).closest('.geogate_country_selector');
		if ($row.siblings('.geogate_country_selector').length > 0) {
			$row.remove();
		} else if ($row.closest('#geogate_country_selector_container').length) {
			alert(geogateSettings.i18n.atLeastOneCountry);
		} else {
			$row.find('select').val('');
		}
	});

	// Country Filtering + Registration mode choices: update the country
	// list heading and explanation right away, so it is always clear
	// whether the list means "allowed" or "blocked" before saving.
	function geogateSyncModeLabels() {
		var mainBlock = $('input[name="geogate_mode"]:checked').val() === 'block';
		$('#geogate_country_list_label').text(mainBlock ? geogateSettings.i18n.blockedCountryCodes : geogateSettings.i18n.allowedCountryCodes);
		$('#geogate_country_list_desc').text(mainBlock ? geogateSettings.i18n.blockedDesc : geogateSettings.i18n.allowedDesc);
		var regBlock = $('input[name="geogate_registration_mode"]:checked').val() === 'block';
		$('#geogate_reg_list_label').text(regBlock ? geogateSettings.i18n.regBlockedLabel : geogateSettings.i18n.regAllowedLabel);
		$('#geogate_reg_list_desc').text(regBlock ? geogateSettings.i18n.regBlockedDesc : geogateSettings.i18n.regAllowedDesc);
	}
	$('input[name="geogate_mode"], input[name="geogate_registration_mode"]').on('change', geogateSyncModeLabels);
	geogateSyncModeLabels();

	// Add new select box when "Add Country" is clicked for registration countries.
	$('#geogate_add_registration_country').on('click', function(){
		var $clone = $('#geogate_registration_country_selector_container .geogate_country_selector:first').clone();
		$clone.find('select').val('');
		$('#geogate_registration_country_selector_container').append($clone);
	});

	// Update secret key preview on input change.
	$('#geogate_secret_key').on('input', function() {
		$('#geogate-secret-preview').text($(this).val() || 'your-secret-key');
	});

	// Show/hide reCAPTCHA v3 threshold and redirect settings.
	function toggleDynamicSettings() {
		var provider = $('select[name="geogate_captcha_provider"]').val();
		if (provider === 'recaptcha_v3') {
			$('.geogate-recaptcha-v3-setting').show();
		} else {
			$('.geogate-recaptcha-v3-setting').hide();
		}

		var redirectEnabled = $('input[name="geogate_enable_redirect"]').prop('checked');
		if (redirectEnabled) {
			$('.geogate-redirect-settings').show();
		} else {
			$('.geogate-redirect-settings').hide();
		}
	}

	// Run on page load and when settings change.
	toggleDynamicSettings();
	$('select[name="geogate_captcha_provider"]').on('change', toggleDynamicSettings);
	$('input[name="geogate_enable_redirect"]').on('change', toggleDynamicSettings);
});
