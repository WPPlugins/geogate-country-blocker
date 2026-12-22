(function () {
	'use strict';
	if (typeof geogate_redirect !== 'undefined' && geogate_redirect.url) {
		window.alert(geogate_redirect.message || '');
		window.location.href = geogate_redirect.url;
	}
})();
