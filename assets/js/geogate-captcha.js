	jQuery(document).ready(function($) {
		var provider = geogateCaptcha.provider;
		var responseToken = '';

		// For reCAPTCHA v3, execute on load
		if (provider === 'recaptcha_v3') {
			grecaptcha.ready(function() {
				grecaptcha.execute(geogateCaptcha.siteKey, {action: 'verify'})
					.then(function(token) {
						responseToken = token;
					});
			});
		}

		$('#geogate-verify-btn').on('click', function() {
			var $btn = $(this);
			var $error = $('#geogate-error');

			// Get token based on provider
			if (provider === 'recaptcha_v3') {
				// Token already loaded
				if (!responseToken) {
					grecaptcha.execute(geogateCaptcha.siteKey, {action: 'verify'})
						.then(function(token) {
							responseToken = token;
							verifyCaptcha(responseToken);
						});
					return;
				}
			} else if (provider === 'recaptcha_v2') {
				responseToken = $('.g-recaptcha-response').val() || '';
			} else if (provider === 'hcaptcha') {
				responseToken = $('[name="h-captcha-response"]').val() || '';
			} else if (provider === 'turnstile') {
				responseToken = $('[name="cf-turnstile-response"]').val() || '';
			}

			if (!responseToken) {
				$error.text(geogateCaptcha.i18n.completeCaptcha).show();
				return;
			}

			verifyCaptcha(responseToken);
		});

		function verifyCaptcha(token) {
			var $btn = $('#geogate-verify-btn');
			var $error = $('#geogate-error');

			$btn.prop('disabled', true).find('span').html(geogateCaptcha.i18n.verifying);
			$error.hide();

			$.ajax({
				url: geogateCaptcha.ajaxUrl,
				type: 'POST',
				data: {
					action: 'geogate_verify_captcha',
					nonce: geogateCaptcha.nonce,
					captcha_response: token
				},
				success: function(response) {
					if (response.success) {
						$btn.find('span').html(geogateCaptcha.i18n.success);
						setTimeout(function() {
							window.location.href = response.data.redirect;
						}, 500);
					} else {
						$error.text(response.data.message || geogateCaptcha.i18n.verificationFailed).show();
						$btn.prop('disabled', false).find('span').html(geogateCaptcha.i18n.verifyContinue);
						// Reset CAPTCHA
						if (provider === 'recaptcha_v2' && typeof grecaptcha !== 'undefined') {
							grecaptcha.reset();
						} else if (provider === 'hcaptcha' && typeof hcaptcha !== 'undefined') {
							hcaptcha.reset();
						} else if (provider === 'turnstile' && typeof turnstile !== 'undefined') {
							turnstile.reset();
						}
					}
				},
				error: function() {
					$error.text(geogateCaptcha.i18n.networkError).show();
					$btn.prop('disabled', false).find('span').html(geogateCaptcha.i18n.verifyContinue);
				}
			});
		}
	});
