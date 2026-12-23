/* UA Pay Box — Freemius + Privat Konvert modal. */
(function () {
	'use strict';
	var D = window.UPB || {};
	var modal, els = {}, currentService = null;

	function paymentComment() {
		var identity = (els.pkIdentity && els.pkIdentity.value || '').trim();
		var email = (els.pkEmail && els.pkEmail.value || D.userEmail || '').trim();
		var mode = currentService && currentService.privatComment || 'email';
		if (currentService && ['domain','domain_email'].indexOf(currentService.privatIdentity) !== -1) {
			identity = identity.replace(/^https?:\/\//i, '').replace(/^www\./i, '').split(/[/?#]/)[0].split(':')[0].trim().toLowerCase();
		}
		var value = mode === 'domain' ? identity : (mode === 'domain_email' ? [email, identity].filter(Boolean).join(' — ') : (email || identity));
		var serviceName = currentService && currentService.name || '';
		return value ? value + ' — ' + serviceName : '';
	}
	function updatePaymentComment() {
		if (els.pkComment) { els.pkComment.textContent = paymentComment(); }
		if (els.pkCopyStatus) { els.pkCopyStatus.textContent = ''; }
	}

	function q(selector, root) { return (root || document).querySelector(selector); }

	function showMessage(message, info) {
		els.msg.textContent = message;
		els.msg.className = 'upb-modal__msg' + (info ? ' is-info' : '');
		els.msg.hidden = false;
		els.body.hidden = true;
	}

	function openModal(id, privatOnly) {
		var service = D.services && D.services[id];
		if (!service || !modal) {
			return;
		}
		currentService = service;
		els.svc.textContent = service.name || '';
		els.price.textContent = service.price || '';
		els.msg.hidden = true;
		els.body.hidden = false;

		var hasFs = !privatOnly && Boolean(service.checkoutUrl);
		var hasPk = Boolean(service.privatEnabled && service.privatUrl);

		els.fsBox.hidden = !hasFs;
		if (hasFs) {
			els.checkout.href = service.checkoutUrl;
		}

		els.pkBox.hidden = !hasPk;
		if (hasPk) {
			els.pkPayee.textContent = service.privatPayee ? ('Отримувач: ' + service.privatPayee) : '';
			els.pkDetails.textContent = service.privatDetails || '';
			if (els.pkDiscount) {
				var original = service.privatPriceOriginal || '';
				var discounted = service.privatPriceDiscounted || '';
				els.pkDiscount.textContent = original && discounted
					? 'Стандартна ціна: ' + original + '. Знижка 20%. До сплати: ' + discounted + '.'
					: 'Знижка 20% буде врахована в сумі платежу, яку покаже підтвердження заявки.';
			}
			els.pkTerm.textContent = service.privatTermLabel || '';
			var domainMode = ['domain','domain_email'].indexOf(service.privatIdentity) !== -1;
			els.pkIdLabel.textContent = domainMode ? 'Домен сайту, до якого прив’язується ліцензія:' : 'Email покупця:';
			els.pkIdentity.value = domainMode ? (D.siteDomain || '') : (D.userEmail || '');
			if (els.pkEmailWrap) els.pkEmailWrap.style.display = service.privatIdentity === 'domain_email' ? 'block' : 'none';
			if (els.pkEmail) els.pkEmail.value = D.userEmail || '';
			updatePaymentComment();
			els.pkCrimeaWrap.hidden = !service.privatBlockRussian;
			els.pkFeedback.hidden = true;
			els.pkFeedback.textContent = '';
			els.pkAudio.hidden = true;
			els.pkAudio.pause();
		}

		if (['active', 'unlimited', 'expiring'].indexOf(service.state) !== -1) {
			showMessage('PRO-доступ уже активний.', true);
		} else if (!hasFs && !hasPk) {
			showMessage('Для цієї послуги ще не налаштовано спосіб оплати. Зверніться до адміністратора.');
		}

		modal.hidden = false;
		document.body.classList.add('upb-lock');
	}

	function closeModal() {
		if (!modal || modal.hidden) { return; }
		modal.hidden = true;
		if (els.pkAudio) { els.pkAudio.pause(); }
		document.body.classList.remove('upb-lock');
	}

	function submitPrivat(event) {
		event.preventDefault();
		if (!currentService) { return; }
		var identity = (els.pkIdentity.value || '').trim();
		var crimeaEl = q('input[name="upb_crimea"]:checked', els.pkForm);
		var crimea = crimeaEl ? crimeaEl.value : '';
		if (currentService.privatBlockRussian && !crimea) {
			els.pkFeedback.hidden = false;
			els.pkFeedback.style.background = '#fee2e2';
			els.pkFeedback.style.color = '#991b1b';
			els.pkFeedback.textContent = 'Будь ласка, виберіть відповідь на питання «Чий Крим?».';
			return;
		}
		els.pkFeedback.hidden = false;
		els.pkFeedback.style.background = '#eff6ff';
		els.pkFeedback.style.color = '#1e3a8a';
		els.pkFeedback.textContent = 'Перевіряємо дані…';
		els.pkAudio.hidden = true;

		fetch(D.privatEndpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				service: currentService.id,
				identity: identity,
				email: currentService.privatIdentity === 'domain_email' ? (els.pkEmail.value || '') : (D.userEmail || (currentService.privatIdentity === 'email' ? identity : '')),
				crimea: crimea
			})
		})
		.then(function (r) { return r.json().then(function (data) { return { status: r.status, data: data }; }); })
		.then(function (res) {
			var d = res.data || {};
			if (res.status >= 400 || d.blocked) {
				els.pkFeedback.style.background = '#fee2e2';
				els.pkFeedback.style.color = '#991b1b';
				els.pkFeedback.textContent = d.message || 'Помилка перевірки.';
				if (d.audio_url) {
					els.pkAudio.src = d.audio_url;
					els.pkAudio.hidden = false;
					try { els.pkAudio.play(); } catch (e) {}
				}
				return;
			}
			els.pkFeedback.style.background = '#dcfce7';
			els.pkFeedback.style.color = '#166534';
			els.pkFeedback.innerHTML = '';
			var p = document.createElement('p');
			p.style.margin = '0 0 8px';
			p.textContent = d.notice || 'Заявку створено.';
			var a = document.createElement('a');
			a.href = d.payment_url || currentService.privatUrl;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			a.className = 'upb-go';
			a.style.display = 'inline-block';
			a.style.background = '#15803d';
			a.style.color = '#fff';
			a.textContent = 'Відкрити Приват Конверт →';
			els.pkFeedback.appendChild(p);
			els.pkFeedback.appendChild(a);
		})
		.catch(function () {
			els.pkFeedback.style.background = '#fee2e2';
			els.pkFeedback.style.color = '#991b1b';
			els.pkFeedback.textContent = 'Помилка з’єднання з сервером.';
		});
	}

	function init() {
		modal = document.getElementById('upb-modal');
		if (!modal) { return; }
		els.svc          = q('[data-upb-svc]', modal);
		els.price        = q('[data-upb-price]', modal);
		els.msg          = q('[data-upb-msg]', modal);
		els.body         = q('[data-upb-body]', modal);
		els.fsBox        = q('[data-upb-fs-box]', modal);
		els.checkout     = q('[data-upb-freemius]', modal);
		els.pkBox        = q('[data-upb-pk-box]', modal);
		els.pkPayee      = q('[data-upb-pk-payee]', modal);
		els.pkDetails    = q('[data-upb-pk-details]', modal);
		els.pkDiscount   = q('[data-upb-pk-discount]', modal);
		els.pkTerm       = q('[data-upb-pk-term]', modal);
		els.pkIdLabel    = q('[data-upb-pk-id-label]', modal);
		els.pkIdentity   = q('[data-upb-pk-identity]', modal);
		els.pkEmailWrap  = q('[data-upb-pk-email-wrap]', modal);
		els.pkEmail      = q('[data-upb-pk-email]', modal);
		els.pkComment    = q('[data-upb-pk-comment]', modal);
		els.pkCopy       = q('[data-upb-pk-copy]', modal);
		els.pkCopyStatus = q('[data-upb-pk-copy-status]', modal);
		els.pkCrimeaWrap = q('[data-upb-pk-crimea-wrap]', modal);
		els.pkForm       = q('[data-upb-pk-form]', modal);
		els.pkFeedback   = q('[data-upb-pk-feedback]', modal);
		els.pkAudio      = q('[data-upb-pk-audio]', modal);

		if (els.pkForm) {
			els.pkForm.addEventListener('submit', submitPrivat);
		}
		if (els.pkIdentity) {
			els.pkIdentity.addEventListener('input', updatePaymentComment);
		}
		if (els.pkEmail) { els.pkEmail.addEventListener('input', updatePaymentComment); }
		if (els.pkCopy) {
			els.pkCopy.addEventListener('click', function () {
				var value = paymentComment();
				if (!value) {
					if (els.pkCopyStatus) { els.pkCopyStatus.textContent = 'Спочатку введіть email або домен.'; }
					return;
				}
				function copied() { if (els.pkCopyStatus) { els.pkCopyStatus.textContent = 'Скопійовано'; } }
				function fallbackCopy() {
					var field = document.createElement('textarea');
					field.value = value; field.style.position = 'fixed'; field.style.opacity = '0';
					document.body.appendChild(field); field.select();
					try { document.execCommand('copy'); copied(); }
					catch (e) { if (els.pkCopyStatus) { els.pkCopyStatus.textContent = 'Не вдалося скопіювати'; } }
					document.body.removeChild(field);
				}
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(value).then(copied).catch(fallbackCopy);
				} else { fallbackCopy(); }
			});
		}
		document.addEventListener('click', function (event) {
			var buy = event.target.closest ? event.target.closest('[data-upb-buy]') : null;
			if (buy) {
				event.preventDefault();
				openModal(buy.getAttribute('data-upb-buy'), buy.getAttribute('data-upb-privat-only') === '1');
				return;
			}
			if (event.target.closest && event.target.closest('[data-upb-close]')) {
				closeModal();
			}
		});
		document.addEventListener('keydown', function (event) {
			if ('Escape' === event.key) { closeModal(); }
		});
	}
	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
	window.UPB = window.UPB || {};
	window.UPB.open = openModal;
})();
