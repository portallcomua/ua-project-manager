(function(){
    if (window.uapmInlineEditorsReady) return;
    window.uapmInlineEditorsReady = true;

    function markRequiredLabels(scope) {
        (scope || document).querySelectorAll('.uapm-field').forEach(function(wrapper){
            var required = wrapper.querySelector('input[required],select[required],textarea[required]');
            var label = wrapper.querySelector('label');
            if (required && label && !label.querySelector('.uapm-required-mark')) {
                var star = document.createElement('span');
                star.className = 'uapm-required-mark';
                star.setAttribute('aria-hidden','true');
                star.textContent = ' *';
                label.appendChild(star);
            }
        });
    }
    markRequiredLabels(document);

    // Live alias check. System slug is canonical; GitHub is never renamed implicitly.
    function uapmNormalizeAlias(value) {
        return String(value || '').trim().toLowerCase()
            .replace(/[.]git$/i, '').replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }
    function uapmAliasFromUrl(value, fallback) {
        try {
            var url = new URL(value, window.location.origin);
            var parts = url.pathname.split('/').filter(Boolean);
            return uapmNormalizeAlias(parts.length ? parts[parts.length - 1] : (fallback || ''));
        } catch (e) { return uapmNormalizeAlias(fallback || ''); }
    }
    function uapmAliasFromRepo(value) {
        var raw = String(value || '').trim();
        raw = raw.replace(/^https?:\/\//i, '');
        if (raw.indexOf('github.com/') === 0) raw = raw.substring(11);
        raw = raw.replace(/[.]git$/i, '');
        while (raw.charAt(raw.length - 1) === '/') raw = raw.slice(0, -1);
        var parts = raw.split('/');
        return parts.length >= 2 ? uapmNormalizeAlias(parts[parts.length - 1]) : '';
    }
    function uapmInstallAliasCheck(form) {
        if (!form || form.dataset.uapmAliasCheckReady === '1') return;
        var slug = form.querySelector('[name="project[slug]"]');
        var page = form.querySelector('[name="project[site_page_url]"],[name="project[product_page_url]"]');
        var github = form.querySelector('[name="project[github_repository]"]');
        var paybox = form.querySelector('#uapm-project-paybox-slug');
        if (!slug) return;
        form.dataset.uapmAliasCheckReady = '1';
        var panel = document.createElement('div');
        panel.className = 'notice notice-info uapm-alias-audit';
        panel.style.cssText = 'margin:12px 0 18px;padding:10px 14px;border-left-width:4px;';
        panel.innerHTML = '<p style="margin:0 0 6px"><strong>Звірка системної назви та аліасів</strong></p><ul style="margin:0 0 0 18px"></ul><p class="description" style="margin:6px 0 0">Системний slug — еталон. Якщо GitHub-поле порожнє, підставляється https://github.com/portallcomua/{slug}. Збережене посилання не перезаписується; перевірте, що репозиторій існує.</p>';
        var list = panel.querySelector('ul');
        var slugWrap = slug.closest('.uapm-field');
        if (slugWrap && slugWrap.parentNode) slugWrap.parentNode.insertBefore(panel, slugWrap.nextSibling);
        function state(label, actual, expected, target) {
            var li = document.createElement('li');
            var ok = actual !== '' && expected !== '' && actual === expected;
            var unknown = actual === '';
            li.style.cssText = unknown ? 'color:#646970' : (ok ? 'color:#008a20' : 'color:#b32d2e;font-weight:600');
            li.textContent = label + ': ' + (unknown ? 'не визначено' : actual) + (unknown ? '' : (ok ? ' ✓' : ' — НЕ ЗБІГАЄТЬСЯ'));
            if (target && !unknown) {
                target.style.borderColor = ok ? '#008a20' : '#d63638';
                target.style.boxShadow = ok ? '0 0 0 1px #008a20' : '0 0 0 1px #d63638';
            }
            if (!unknown && !ok) panel.className = 'notice notice-warning uapm-alias-audit';
            return li;
        }
        function refresh() {
            panel.className = 'notice notice-info uapm-alias-audit';
            var expected = uapmNormalizeAlias(slug.value);
            if (page && expected) {
                page.value = new URL('/' + expected + '/', window.location.origin).toString();
                page.dataset.pageAlias = expected;
            }
            list.innerHTML = '';
            list.appendChild(state('Сторінка продукту', page ? uapmAliasFromUrl(page.value, page.dataset.pageAlias || '') : '', expected, page));
            list.appendChild(state('GitHub репозиторій', github ? uapmAliasFromRepo(github.value) : '', expected, github));
            list.appendChild(state('Pay Box', paybox ? uapmNormalizeAlias(paybox.value) : '', expected, paybox));
        }
        [slug, page, github].forEach(function(field) {
            if (!field) return;
            field.addEventListener('input', refresh);
            field.addEventListener('change', refresh);
        });
        refresh();
    }
    document.querySelectorAll('.uapm-project-main-form').forEach(uapmInstallAliasCheck);

    function addMessage(box, message, type) {
        var old = box.querySelector('.uapm-inline-message');
        if (old) old.remove();
        var el = document.createElement('div');
        el.className = 'notice ' + (type === 'success' ? 'notice-success' : 'notice-error') + ' uapm-inline-message';
        var p = document.createElement('p');
        p.textContent = message;
        el.appendChild(p);
        box.insertBefore(el, box.firstChild);
    }

    function makeEditorRow(sourceRow, kind) {
        var tr = document.createElement('tr');
        tr.className = 'uapm-inline-editor-row';
        var td = document.createElement('td');
        td.colSpan = sourceRow.children.length || 1;
        var box = document.createElement('div');
        box.className = 'uapm-inline-editor uapm-inline-editor-' + kind;
        box.setAttribute('aria-live', 'polite');
        box.innerHTML = '<p class="description">Завантаження форми…</p>';
        td.appendChild(box);
        tr.appendChild(td);
        sourceRow.parentNode.insertBefore(tr, sourceRow.nextSibling);
        return {row:tr, box:box};
    }

    var editorHtmlCache = Object.create(null);
    function preloadEditor(link) {
        if (!link || editorHtmlCache[link.href]) return;
        editorHtmlCache[link.href] = fetch(link.href, {credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.text(); })
            .catch(function(err){ delete editorHtmlCache[link.href]; throw err; });
    }

    function loadEditor(link, kind, sourceRow) {
        var existing = sourceRow.nextElementSibling;
        if (existing && existing.classList.contains('uapm-inline-editor-row')) {
            existing.remove();
            return;
        }
        var editor = makeEditorRow(sourceRow, kind);
        var htmlPromise = editorHtmlCache[link.href] || (preloadEditor(link), editorHtmlCache[link.href]);
        htmlPromise
            .then(function(html){
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var projectForm = kind === 'project' ? doc.querySelector('.uapm-project-main-form') : null;
                var root = kind === 'project' ? (projectForm && projectForm.closest('.uapm-form')) : doc.querySelector('.upb-wrap');
                if (!root) throw new Error('Не вдалося знайти форму редагування.');
                editor.box.innerHTML = root.outerHTML;
                // Scripts inserted through innerHTML are inert. Recreate them as live
                // script elements so delegated form widgets and wp_editor bootstrap run.
                editor.box.querySelectorAll('script').forEach(function(oldScript){
                    var liveScript = document.createElement('script');
                    Array.prototype.slice.call(oldScript.attributes).forEach(function(attr){ liveScript.setAttribute(attr.name, attr.value); });
                    liveScript.text = oldScript.textContent || '';
                    oldScript.parentNode.replaceChild(liveScript, oldScript);
                });
                markRequiredLabels(editor.box);
                var editorForm = kind === 'project' ? editor.box.querySelector('.uapm-project-main-form') : editor.box.querySelector('.upb-wrap form');
                if (!editorForm) throw new Error('Не знайдено основну форму збереження проєкту.');
                editorForm.noValidate = true;
                editor.box.querySelectorAll('input[required],select[required],textarea[required]').forEach(function(field){
                    var label = field.id ? editor.box.querySelector('label[for="' + field.id.replace(/"/g, '\\"') + '"]') : null;
                    if (!label) label = field.closest('label');
                    if (label && !label.querySelector('.uapm-required-mark')) {
                        var mark = document.createElement('span');
                        mark.className = 'uapm-required-mark';
                        mark.setAttribute('aria-hidden','true');
                        mark.textContent = ' *';
                        label.appendChild(mark);
                    }
                    field.setAttribute('aria-required','true');
                });
                editor.box.dataset.kind = kind;
                editor.box.dataset.sourceUrl = link.href;
                editor.box.dataset.recordId = kind === 'project'
                    ? ((link.href.match(/[?&]edit_project=(\d+)/)||[])[1]||'0')
                    : ((link.href.match(/[?&]id=(\d+)/)||[])[1]||'0');
                editor.box.scrollIntoView({behavior:'smooth',block:'nearest'});
            })
            .catch(function(err){
                addMessage(editor.box, 'Не вдалося відкрити форму: '+err.message, 'error');
            });
    }

    document.addEventListener('pointerover', function(e){
        var link = e.target.closest('.upb-wrap table a[href*="action=edit"][href*="id="]');
        if (link) preloadEditor(link);
    }, true);
    document.addEventListener('focusin', function(e){
        var link = e.target.closest('.upb-wrap table a[href*="action=edit"][href*="id="]');
        if (link) preloadEditor(link);
    }, true);

    document.addEventListener('click', function(e){
        // Project editing must use the complete PHP-rendered page. The former
        // inline extraction copied only the main .uapm-form wrapper and silently
        // omitted the sibling product-page, advertiser, Pay Box, click-counter
        // and PRO panels. Let project links navigate normally so every field,
        // footer/advertising setting and the Save button remain available.
        var serviceLink = e.target.closest('.upb-wrap table a[href*="action=edit"][href*="id="]');
        if (!serviceLink || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        var row = serviceLink.closest('tr');
        if (!row) return;
        e.preventDefault();
        loadEditor(serviceLink, 'paybox', row);
    });

    document.addEventListener('change', function(e){
        if (e.target && e.target.id === 'uapm-project-type') {
            var editor = e.target.closest('.uapm-inline-editor, .uapm-form');
            var wrap = editor && editor.querySelector('#uapm-custom-type-wrap');
            var custom = editor && editor.querySelector('#uapm-custom-project-type');
            var isCustom = e.target.value === 'custom';
            if (wrap) wrap.style.display = isCustom ? 'block' : 'none';
            if (custom) {
                custom.required = isCustom;
                custom.setAttribute('aria-required', isCustom ? 'true' : 'false');
                markRequiredLabels(editor);
                if (!isCustom) {
                    custom.classList.remove('uapm-invalid');
                    custom.removeAttribute('aria-invalid');
                    var fieldWrap = custom.closest('.uapm-field');
                    if (fieldWrap) fieldWrap.classList.remove('uapm-field-invalid');
                }
            }
        }
    });

    function markInvalidField(field) {
        if (!field || !field.matches('input,select,textarea')) return;
        field.classList.add('uapm-invalid');
        field.setAttribute('aria-invalid', 'true');
        var wrap = field.closest('.uapm-field');
        if (wrap) wrap.classList.add('uapm-field-invalid');
    }

    document.addEventListener('input', function(e){
        var field = e.target;
        if (!field || !field.matches('.uapm-inline-editor input, .uapm-inline-editor select, .uapm-inline-editor textarea')) return;
        if (field.checkValidity()) {
            field.classList.remove('uapm-invalid');
            field.removeAttribute('aria-invalid');
            var wrap = field.closest('.uapm-field');
            if (wrap) wrap.classList.remove('uapm-field-invalid');
        }
    });

    document.addEventListener('focusout', function(e){
        var field = e.target;
        var form = field && field.closest('.uapm-inline-editor form, .uapm-project-main-form');
        if (!form || !field.matches('input,select,textarea') || !field.checkValidity()) return;
        window.setTimeout(function(){
            var next = form.querySelector('.uapm-invalid');
            if (next && next !== field) {
                next.scrollIntoView({behavior:'smooth',block:'center'});
                if (typeof next.focus === 'function') next.focus({preventScroll:true});
            }
        }, 120);
    });

    document.addEventListener('invalid', function(e){
        var field = e.target;
        if (!field || !field.closest('.uapm-inline-editor')) return;
        markInvalidField(field);
        var editor = field.closest('.uapm-inline-editor');
        if (!editor.dataset.validationScrollPending) {
            editor.dataset.validationScrollPending = '1';
            window.setTimeout(function(){
                delete editor.dataset.validationScrollPending;
                var first = editor.querySelector('.uapm-invalid');
                if (first) {
                    first.scrollIntoView({behavior:'smooth',block:'center'});
                    if (typeof first.focus === 'function') first.focus({preventScroll:true});
                }
            }, 0);
        }
    }, true);

    document.addEventListener('click', function(e){
        var picker = e.target.closest('.uapm-inline-editor .upb-pick-audio');
        if (!picker) return;
        e.preventDefault();
        if (!window.wp || !wp.media) return;
        var scope = picker.closest('.upb-wrap'); var target = scope ? scope.querySelector(picker.getAttribute('data-target')) : null;
        if (!target) return;
        var frame = wp.media({title:'Оберіть аудіофайл',library:{type:'audio'},button:{text:'Використати аудіо'},multiple:false});
        frame.on('select', function(){
            var item = frame.state().get('selection').first().toJSON();
            if (item && item.url) target.value = item.url;
        });
        frame.open();
    });

    function refreshListRow(box, sourceRow, kind, id) {
        var base = kind === 'project'
            ? window.location.origin + window.location.pathname + '?page=uapm-projects'
            : window.location.origin + window.location.pathname + '?page=uapm-paybox-services';
        return fetch(base, {credentials:'same-origin'})
            .then(function(r){return r.text();})
            .then(function(html){
                var doc = new DOMParser().parseFromString(html,'text/html');
                var selector = kind === 'project' ? '.uapm-table tbody tr' : '.upb-wrap table tbody tr';
                var rows = Array.prototype.slice.call(doc.querySelectorAll(selector));
                var fresh = rows.find(function(tr){
                    var a = tr.querySelector('a[href*="' + (kind === 'project' ? 'edit_project=' : 'action=edit') + '"]');
                    if (!a) return false;
                    var match = kind === 'project'
                        ? a.href.match(/[?&]edit_project=(\d+)/)
                        : a.href.match(/[?&]id=(\d+)/);
                    return match && match[1] === String(id);
                });
                if (fresh && sourceRow.parentNode) sourceRow.parentNode.replaceChild(fresh.cloneNode(true), sourceRow);
            })
            .catch(function(){});
    }

    document.addEventListener('click', function(e){
        var aiButton = e.target.closest('#uapm-ai-generate-marketing');
        if (!aiButton) return;
        e.preventDefault();
        var form = aiButton.closest('form');
        var box = aiButton.closest('.uapm-inline-editor') || aiButton.closest('.uapm-form');
        if (!form || !box || aiButton.disabled) return;
        var progress = box.querySelector('#uapm-ai-analysis-progress');
        var bar = box.querySelector('#uapm-ai-analysis-bar');
        var message = box.querySelector('#uapm-ai-analysis-message');
        progress.querySelectorAll('.notice').forEach(function(node){ node.remove(); });
        bar.classList.remove('uapm-ai-progress-error');
        var startNonce = form.querySelector('[name="uapm_ai_nonce"]');
        var statusNonce = form.querySelector('[name="uapm_ai_status_nonce"]');
        var projectId = form.querySelector('[name="project_id"]');
        if (!startNonce || !statusNonce || !projectId) {
            addMessage(box, 'Не знайдено дані безпеки або ID проєкту для AI-аналізу.', 'error');
            return;
        }
        progress.style.display = 'block';
        bar.value = 2;
        message.textContent = 'Запуск аналізу…';
        aiButton.disabled = true;
        var originalText = aiButton.textContent;
        aiButton.textContent = 'Аналіз триває…';
        var startData = new FormData();
        startData.append('action', 'uapm_start_ai_marketing');
        startData.append('project_id', projectId.value);
        startData.append('uapm_ai_nonce', startNonce.value);
        fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:startData})
            .then(function(r){return r.json();})
            .then(function(res){
                if (!res.success) throw new Error(res.data && res.data.message ? res.data.message : 'Не вдалося запустити AI-аналіз.');
                var jobId = res.data.job_id;
                var pollFailures = 0;
                function poll(){
                    var pollData = new FormData();
                    pollData.append('action', 'uapm_poll_ai_marketing');
                    pollData.append('nonce', statusNonce.value);
                    pollData.append('job_id', jobId);
                    fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:pollData})
                        .then(function(r){return r.json();})
                        .then(function(status){
                            if (!status.success) throw new Error(status.data && status.data.message ? status.data.message : 'Не вдалося отримати стан аналізу.');
                            pollFailures = 0;
                            var state = status.data;
                            bar.value = Math.max(0, Math.min(100, parseInt(state.progress || 0, 10)));
                            message.textContent = state.message || 'Аналіз триває…';
                            if (state.status === 'queued' || state.status === 'running') {
                                window.setTimeout(poll, 1200);
                                return;
                            }
                            aiButton.disabled = false;
                            aiButton.textContent = originalText;
                            if (state.status === 'completed') {
                                Object.keys(state.fields || {}).forEach(function(key){
                                    var field = form.querySelector('[name="project[' + key + ']"]');
                                    if (field) {
                                        field.value = state.fields[key];
                                        field.dispatchEvent(new Event('input', {bubbles:true}));
                                        field.dispatchEvent(new Event('change', {bubbles:true}));
                                    }
                                    if (key === 'product_description' && window.tinymce && tinymce.get('uapm_product_description_editor')) {
                                        tinymce.get('uapm_product_description_editor').setContent(state.fields[key] || '');
                                    }
                                });
                                progress.querySelectorAll('.notice').forEach(function(node){ node.remove(); });
                                var result = document.createElement('p');
                                result.className = 'notice notice-success';
                                result.style.padding = '8px 12px';
                                result.textContent = state.message || 'AI-аналіз завершено.';
                                progress.appendChild(result);
                            } else {
                                progress.querySelectorAll('.notice').forEach(function(node){ node.remove(); });
                                var error = document.createElement('p');
                                error.className = 'notice notice-error';
                                error.style.padding = '8px 12px';
                                error.textContent = state.message || state.error || 'AI-аналіз завершився помилкою.';
                                progress.appendChild(error);
                            }
                        })
                        .catch(function(err){
                            pollFailures++;
                            if (pollFailures <= 3) {
                                message.textContent = 'Тимчасова помилка з’єднання. Повторна перевірка стану (' + pollFailures + '/3)…';
                                window.setTimeout(poll, 1800 * pollFailures);
                                return;
                            }
                            aiButton.disabled = false;
                            aiButton.textContent = originalText;
                            message.textContent = 'Помилка: ' + (err.message || err) + ' Натисніть кнопку аналізу, щоб повторити спробу.';
                            bar.classList.add('uapm-ai-progress-error');
                        });
                }
                poll();
            })
            .catch(function(err){
                aiButton.disabled = false;
                aiButton.textContent = originalText;
                message.textContent = 'Помилка: ' + (err.message || err);
            });
    });

    document.addEventListener('click', function(e){
        var uploadButton = e.target.closest('.uapm-upload-project-screenshots');
        if (!uploadButton) return;
        e.preventDefault();
        var form = uploadButton.closest('form');
        if (!form || uploadButton.disabled) return;
        var data = new FormData(form);
        data.set('action', 'uapm_upload_project_screenshots');
        uploadButton.disabled = true;
        var oldText = uploadButton.textContent;
        uploadButton.textContent = 'Завантаження…';
        fetch(form.action, {method:'POST', body:data, credentials:'same-origin', redirect:'follow'})
            .then(function(response){
                var url = new URL(response.url || form.action, window.location.href);
                var message = url.searchParams.get('uapm_message');
                if (!response.ok || url.searchParams.get('uapm_notice') === 'error') {
                    throw new Error(message || 'Не вдалося завантажити скриншоти в GitHub.');
                }
                if (url.searchParams.get('uapm_notice') !== 'success') {
                    throw new Error('Сервер не підтвердив завантаження скриншотів.');
                }
                addMessage(form.closest('.uapm-inline-editor') || form.closest('.uapm-form'), message || 'Скриншоти завантажено в GitHub.', 'success');
            })
            .catch(function(error){
                addMessage(form.closest('.uapm-inline-editor') || form.closest('.uapm-form'), error.message, 'error');
            })
            .finally(function(){ uploadButton.disabled = false; uploadButton.textContent = oldText; });
    });

    document.addEventListener('submit', function(e){
        var form = e.target;
        if (!form || !form.classList.contains('uapm-project-main-form')) return;
        var invalid = Array.prototype.slice.call(form.querySelectorAll('input,select,textarea')).filter(function(field){
            if (field.disabled || field.type === 'hidden' || field.closest('[style*="display:none"]')) return false;
            return field.willValidate && !field.checkValidity();
        });
        if (!invalid.length) return;
        e.preventDefault();
        invalid.forEach(markInvalidField);
        var summary = form.querySelector('.uapm-validation-summary');
        if (!summary) {
            summary = document.createElement('div');
            summary.className = 'notice notice-error uapm-validation-summary';
            form.insertBefore(summary, form.firstChild);
        }
        summary.textContent = 'Перевірте поля, позначені червоною рамкою. Помилок: ' + invalid.length + '.';
        invalid[0].scrollIntoView({behavior:'smooth',block:'center'});
        if (typeof invalid[0].focus === 'function') invalid[0].focus({preventScroll:true});
    });

    document.addEventListener('submit', function(e){
        var form = e.target;
        var box = form.closest('.uapm-inline-editor');
        if (!box) return;
        var action = form.querySelector('input[name="action"]');
        if (!action) return;
        var kind = box.dataset.kind;
        var isProject = kind === 'project' && action.value === 'uapm_save_project';
        var isPaybox = kind === 'paybox' && action.value === 'uapm_upb_save_service';
        if (!isProject && !isPaybox) return;

        e.preventDefault();
        var invalidFields = Array.prototype.slice.call(form.querySelectorAll('input,select,textarea')).filter(function(field){
            if (field.disabled || field.type === 'hidden' || (field.closest('[style*="display:none"]'))) return false;
            return field.willValidate && !field.checkValidity();
        });
        if (invalidFields.length) {
            invalidFields.forEach(markInvalidField);
            addMessage(box, 'Перевірте обов’язкові поля та формат значень. Підсвічено всі помилки.', 'error');
            invalidFields[0].scrollIntoView({behavior:'smooth',block:'center'});
            if (typeof invalidFields[0].focus === 'function') invalidFields[0].focus({preventScroll:true});
            return;
        }
        var button = form.querySelector('[type="submit"]');
        if (button) { button.disabled = true; button.dataset.oldText = button.textContent; button.textContent = 'Збереження…'; }
        var data = new FormData(form);
        if (isProject || isPaybox) data.append('uapm_ajax', '1');
        var requestUrl = (isProject || isPaybox)
            ? (window.uapmAdminConfig && window.uapmAdminConfig.ajaxUrl ? window.uapmAdminConfig.ajaxUrl : (window.ajaxurl || ''))
            : form.action;
        if (!requestUrl) {
            addMessage(box, 'WordPress не передав адресу admin-ajax.php. Оновіть сторінку адміністратора та повторіть спробу.', 'error');
            if (button) { button.disabled = false; button.textContent = button.dataset.oldText || 'Зберегти'; }
            return;
        }
        var actualRequestUrl = requestUrl;
        var requestOptions = {method:'POST',body:data,credentials:'same-origin',redirect:'follow',headers:{'X-Requested-With':'XMLHttpRequest'}};
        fetch(requestUrl, requestOptions).then(function(response){
            // Some hosts return 404 for admin-ajax.php while admin-post.php remains available.
            // The same authenticated handler supports both endpoints and returns JSON for this request.
            if ((isProject || isPaybox) && response.status === 404 && form.action && form.action !== requestUrl) {
                actualRequestUrl = form.action;
                return fetch(form.action, requestOptions);
            }
            return response;
        }).then(function(response){
                if (isPaybox) {
                    return response.text().then(function(raw){
                        var payload = null;
                        try { payload = JSON.parse(raw); } catch(parseError) {}
                        if (!response.ok || !payload || !payload.success) {
                            var message = payload && payload.data && payload.data.message
                                ? payload.data.message
                                : 'Сервер не підтвердив збереження Pay Box (HTTP ' + response.status + ').';
                            throw new Error(message);
                        }
                        return payload;
                    });
                }
                if (isProject) {
                    return response.text().then(function(raw){
                        var payload = null;
                        try { payload = JSON.parse(raw); } catch(parseError) {}
                        if (!response.ok || !payload || !payload.success) {
                            var message = payload && payload.data && payload.data.message
                                ? payload.data.message
                                : (raw && raw.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, ' ').replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, ' ').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 280))
                                    || 'Сервер не підтвердив збереження. Оновіть форму та повторіть спробу.';
                            throw new Error(message + ' (HTTP ' + response.status + '; ' + actualRequestUrl + ')');
                        }
                        return payload;
                    });
                }
                var finalUrl = response.url || '';
                var finalParams = new URL(finalUrl, window.location.href).searchParams;
                var success = finalParams.get('upb_notice') === 'saved' || finalParams.get('pb_saved') === '1';
                if (!response.ok || !success) {
                    var serverMessage = finalParams.get('upb_message');
                    throw new Error(serverMessage || 'Не вдалося зберегти послугу. Перевірте поля.');
                }
                return {success:true};
            }).then(function(payload){
                if (isProject && payload && payload.data) {
                    var pageField = box.querySelector('#uapm-project-site-page-url');
                    var pageUrl = payload.data.product_page_url || '';
                    if (pageField) {
                        pageField.value = pageUrl;
                        var pageWrap = pageField.parentNode;
                        var pageLink = pageWrap && pageWrap.querySelector('.uapm-generated-page-link');
                        if (pageUrl && pageWrap) {
                            if (!pageLink) {
                                pageLink = document.createElement('p');
                                pageLink.className = 'uapm-generated-page-link';
                                pageWrap.appendChild(pageLink);
                            }
                            pageLink.innerHTML = '';
                            var link = document.createElement('a');
                            link.href = pageUrl;
                            link.target = '_blank';
                            link.rel = 'noopener noreferrer';
                            link.textContent = 'Відкрити сторінку проєкту';
                            pageLink.appendChild(link);
                        } else if (pageLink) pageLink.remove();
                    }
                    var logoField = box.querySelector('#uapm-logo-url');
                    var logoPreview = box.querySelector('#uapm-logo-preview');
                    if (logoField && payload.data.logo_url) logoField.value = payload.data.logo_url;
                    if (logoPreview && payload.data.logo_url) {
                        logoPreview.src = payload.data.logo_url;
                        logoPreview.style.display = '';
                    }
                    var statusLines = [];
                    if (payload.data.github_asset_sync_status) statusLines.push('GitHub: ' + payload.data.github_asset_sync_status);
                    if (payload.data.product_page_generation_status) statusLines.push('Сторінка: ' + payload.data.product_page_generation_status);
                    if (payload.data.project_sync_status) statusLines.push('Автоматизація: ' + payload.data.project_sync_status);
                    if (statusLines.length) {
                        var statusBox = box.querySelector('.uapm-project-sync-status');
                        if (!statusBox) {
                            statusBox = document.createElement('p');
                            statusBox.className = 'uapm-project-sync-status description';
                            box.querySelector('.uapm-project-main-form').appendChild(statusBox);
                        }
                        statusBox.textContent = statusLines.join(' | ');
                    }
                }
                var editorRow = box.closest('tr');
                var sourceRow = editorRow ? editorRow.previousElementSibling : null;
                var id = box.dataset.recordId || (isProject ? (data.get('project_id')||'0') : (data.get('id')||'0'));
                box.querySelectorAll('.uapm-invalid').forEach(function(field){field.classList.remove('uapm-invalid');field.removeAttribute('aria-invalid');});
                box.querySelectorAll('.uapm-field-invalid').forEach(function(field){field.classList.remove('uapm-field-invalid');});
                var saveMessage = payload && payload.data && payload.data.message ? payload.data.message : 'Зміни збережено.';
                if (payload && payload.data && payload.data.warnings && payload.data.warnings.length) {
                    saveMessage += ' Попередження синхронізації: ' + payload.data.warnings.join(' | ');
                }
                addMessage(box, saveMessage, 'success');
                if (button) { button.disabled = false; button.textContent = button.dataset.oldText || 'Зберегти зміни'; }
                if (sourceRow && isProject) {
                    var editorRow = box.closest('.uapm-inline-editor-row');
                    refreshListRow(box, sourceRow, 'project', id).then(function(){
                        window.setTimeout(function(){ if (editorRow && editorRow.parentNode) editorRow.remove(); }, 900);
                    });
                }
            })
            .catch(function(err){
                addMessage(box, err.message + ' Незбережені значення залишено у формі.', 'error');
                if (button) { button.disabled = false; button.textContent = button.dataset.oldText || 'Зберегти'; }
            });
    });

    function uapmDescriptionValue() {
        if (window.tinymce && tinymce.get('uapm_product_description_editor')) {
            return tinymce.get('uapm_product_description_editor').getContent();
        }
        var field = document.getElementById('uapm_product_description_editor');
        return field ? field.value : '';
    }

    function uapmBindDescriptionDrop() {
        if (!window.tinymce) return;
        var editor = tinymce.get('uapm_product_description_editor');
        if (!editor || editor._uapmDropBound) return;
        editor._uapmDropBound = true;
        editor.on('dragover', function(event){ event.preventDefault(); });
        editor.on('drop', function(event){
            var code = event.dataTransfer && event.dataTransfer.getData('text/plain');
            if (code && code.indexOf('[uapm_project_field') === 0) {
                event.preventDefault();
                editor.selection.setContent(code);
            }
        });
    }

    document.addEventListener('click', function(event) {
        var open = event.target.closest('#uapm-open-product-description');
        if (open) {
            var modal = open.closest('.uapm-form') && open.closest('.uapm-form').querySelector('#uapm-product-description-modal');
            if (!modal) modal = document.getElementById('uapm-product-description-modal');
            if (!modal) return;
            modal.style.display = 'block';
            if (window.wp && wp.editor && (!window.tinymce || !tinymce.get('uapm_product_description_editor'))) {
                wp.editor.initialize('uapm_product_description_editor', {
                    tinymce: {wpautop:true, toolbar1:'formatselect,bold,italic,bullist,numlist,link,unlink,undo,redo', toolbar2:'alignleft,aligncenter,alignright,removeformat'},
                    quicktags:true,
                    mediaButtons:true
                });
            }
            window.setTimeout(uapmBindDescriptionDrop, 250);
            return;
        }

        var close = event.target.closest('#uapm-close-product-description');
        if (close) {
            var closeModal = close.closest('#uapm-product-description-modal');
            if (closeModal) closeModal.style.display = 'none';
            return;
        }

        var copy = event.target.closest('#uapm-copy-project-description');
        if (copy) {
            var scope = copy.closest('.uapm-form') || document;
            var shortcode = scope.querySelector('#uapm-project-description-shortcode');
            if (!shortcode) return;
            var value = shortcode.textContent;
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value);
            } else {
                var temp = document.createElement('textarea');
                temp.value = value;
                document.body.appendChild(temp);
                temp.select();
                try { document.execCommand('copy'); } finally { temp.remove(); }
            }
            return;
        }

        var insert = event.target.closest('[data-uapm-insert]');
        if (insert) {
            var code = insert.getAttribute('data-uapm-insert') || '';
            if (window.tinymce && tinymce.get('uapm_product_description_editor')) {
                tinymce.get('uapm_product_description_editor').execCommand('mceInsertContent', false, code);
            } else {
                var area = document.getElementById('uapm_product_description_editor');
                if (area) {
                    var start = area.selectionStart || 0, finish = area.selectionEnd || 0;
                    area.value = area.value.slice(0, start) + code + area.value.slice(finish);
                    area.selectionStart = area.selectionEnd = start + code.length;
                    area.focus();
                }
            }
            return;
        }

        var save = event.target.closest('#uapm-save-product-description-modal');
        if (save) {
            var saveModal = save.closest('#uapm-product-description-modal');
            if (!saveModal) return;
            var projectId = parseInt(saveModal.dataset.projectId || '0', 10);
            if (!projectId) { saveModal.style.display = 'none'; return; }
            var saveData = new FormData();
            saveData.append('action', 'uapm_save_product_description');
            saveData.append('nonce', saveModal.dataset.saveNonce || '');
            saveData.append('project_id', String(projectId));
            saveData.append('content', uapmDescriptionValue());
            save.disabled = true;
            fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:saveData})
                .then(function(response){ return response.json().then(function(result){ if(!response.ok || !result.success) throw new Error(result.data && result.data.message ? result.data.message : 'Не вдалося зберегти опис.'); return result; }); })
                .then(function(){ saveModal.style.display = 'none'; })
                .catch(function(error){ window.alert(error.message || error); })
                .finally(function(){ save.disabled = false; });
            return;
        }

        var preview = event.target.closest('#uapm-preview-product-description');
        if (preview) {
            var previewModal = preview.closest('#uapm-product-description-modal');
            var pane = previewModal && previewModal.querySelector('#uapm-product-description-preview');
            if (!previewModal || !pane) return;
            var previewData = new FormData();
            previewData.append('action', 'uapm_preview_product_description');
            previewData.append('nonce', previewModal.dataset.previewNonce || '');
            previewData.append('project_id', previewModal.dataset.projectId || '0');
            previewData.append('content', uapmDescriptionValue());
            preview.disabled = true;
            fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:previewData})
                .then(function(response){ return response.json().then(function(result){ if(!response.ok || !result.success) throw new Error(result.data && result.data.message ? result.data.message : 'Не вдалося створити попередній перегляд.'); return result; }); })
                .then(function(result){
                    pane.srcdoc = '<!doctype html><html><head><meta charset=utf-8><style>body{font:16px/1.65 Arial,sans-serif;padding:24px;color:#202124}img{max-width:100%;height:auto}a{color:#2563eb}</style></head><body>' + result.data.html + '</body></html>';
                    pane.style.display = 'block';
                })
                .catch(function(error){
                    pane.srcdoc = '<!doctype html><html><body style="font:16px Arial;padding:24px">' + String(error.message || error) + '</body></html>';
                    pane.style.display = 'block';
                })
                .finally(function(){ preview.disabled = false; });
        }
    });

    document.addEventListener('dragstart', function(event) {
        var button = event.target.closest('[data-uapm-insert]');
        if (!button || !event.dataTransfer) return;
        event.dataTransfer.setData('text/plain', button.getAttribute('data-uapm-insert') || '');
        event.dataTransfer.effectAllowed = 'copy';
    });
})();