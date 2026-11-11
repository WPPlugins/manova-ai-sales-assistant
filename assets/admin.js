/* Manova settings page: the widget checkbox saves itself, and disconnecting asks first. */
document.addEventListener('DOMContentLoaded', function () {
	document.querySelectorAll('.manova .mv-autosubmit').forEach(function (box) {
		box.addEventListener('change', function () { box.form.submit(); });
	});
	document.querySelectorAll('.manova .mv-confirm').forEach(function (button) {
		button.form.addEventListener('submit', function (event) {
			if (!window.confirm(window.manovaAdmin ? window.manovaAdmin.confirmDisconnect : '')) event.preventDefault();
		});
	});
});
