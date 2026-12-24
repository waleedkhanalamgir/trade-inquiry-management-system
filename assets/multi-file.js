// Multi-file picker: small preview and a cross per file, up to data-max files
// (saved ones included). Works for rows and modals added after page load.
(function () {
    var stores = new WeakMap();

    function storeFor(input) {
        if (!stores.has(input)) stores.set(input, new DataTransfer());
        return stores.get(input);
    }
    function sizeLabel(bytes) {
        return bytes < 1048576 ? Math.max(1, Math.round(bytes / 1024)) + ' KB' : (bytes / 1048576).toFixed(1) + ' MB';
    }
    function extOf(name) {
        return (String(name).split('.').pop() || 'file').slice(0, 4).toUpperCase();
    }
    function savedFiles(box) {
        try { return JSON.parse(box.getAttribute('data-existing') || '[]'); } catch (e) { return []; }
    }
    function kept(box) {
        var removed = box.querySelectorAll('input[name="remove_attachments[]"]').length;
        return savedFiles(box).length - removed;
    }
    function chip(name, meta, thumbUrl, onRemove, href, onPreview) {
        var el = document.createElement('div');
        el.className = 'mf-chip';
        var thumb = document.createElement('span');
        thumb.className = 'mf-thumb';
        if (thumbUrl) {
            var img = document.createElement('img');
            img.src = thumbUrl;
            img.alt = '';
            img.onerror = function () { thumb.textContent = extOf(name); };
            thumb.appendChild(img);
        } else {
            thumb.textContent = extOf(name);
        }
        el.appendChild(thumb);
        var label = document.createElement(href ? 'a' : 'span');
        label.className = 'mf-name';
        label.textContent = name;
        label.title = name;
        if (href) label.href = href;
        else if (onPreview) {
            label.classList.add('mf-preview');
            label.title = 'Preview ' + name;
            label.addEventListener('click', onPreview);
        }
        el.appendChild(label);
        var small = document.createElement('small');
        small.className = 'text-muted';
        small.textContent = meta;
        el.appendChild(small);
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'mf-x';
        x.setAttribute('aria-label', 'Remove ' + name);
        x.innerHTML = '&times;';
        x.addEventListener('click', onRemove);
        el.appendChild(x);
        return el;
    }
    function render(box) {
        var input = box.querySelector('.mf-input');
        var list = box.querySelector('.mf-list');
        var max = parseInt(box.getAttribute('data-max'), 10) || 5;
        list.innerHTML = '';
        var removedValues = Array.prototype.map.call(
            box.querySelectorAll('input[name="remove_attachments[]"]'),
            function (i) { return i.value; }
        );
        savedFiles(box).forEach(function (f) {
            if (removedValues.indexOf(f.value) >= 0) return;
            list.appendChild(chip(f.name, 'Saved', /\.(jpe?g|png|gif)$/i.test(f.value) ? f.url + '&inline=1' : null, function () {
                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'remove_attachments[]';
                hidden.value = f.value;
                box.appendChild(hidden);
                render(box);
            }, f.url));
        });
        var store = storeFor(input);
        Array.prototype.forEach.call(store.files, function (file, i) {
            var thumb = /^image\/(jpeg|png|gif)$/.test(file.type) ? URL.createObjectURL(file) : null;
            list.appendChild(chip(file.name, sizeLabel(file.size), thumb, function () {
                var next = new DataTransfer();
                Array.prototype.forEach.call(store.files, function (f, n) { if (n !== i) next.items.add(f); });
                stores.set(input, next);
                input.files = next.files;
                setMessage(box, '');
                render(box);
            }, null, function () {
                if (window.fpPreview) window.fpPreview(file.name, file);
            }));
        });
    }
    function setMessage(box, text) {
        var msg = box.querySelector('.mf-msg');
        msg.textContent = text;
        msg.hidden = !text;
    }

    // True when the file matches the input's accept list (e.g. ".pdf,image/*").
    function accepted(input, file) {
        var rules = (input.getAttribute('accept') || '').split(',').map(function (r) { return r.trim().toLowerCase(); }).filter(Boolean);
        if (!rules.length) return true;
        var name = file.name.toLowerCase(), type = (file.type || '').toLowerCase();
        return rules.some(function (r) {
            if (r.charAt(0) === '.') return name.slice(-r.length) === r;
            if (r.slice(-2) === '/*') return type.indexOf(r.slice(0, -1)) === 0;
            return type === r;
        });
    }

    // Adds picked or dropped files to the box, within its limit and accept list.
    function addFiles(box, files) {
        var input = box.querySelector('.mf-input');
        var max = parseInt(box.getAttribute('data-max'), 10) || 5;
        var store = storeFor(input);
        var skipped = 0, wrongType = 0;
        Array.prototype.forEach.call(files, function (file) {
            if (!accepted(input, file)) { wrongType++; return; }
            if (kept(box) + store.files.length >= max) { skipped++; return; }
            store.items.add(file);
        });
        input.files = store.files;
        var msg = [];
        if (skipped) msg.push('You can attach up to ' + max + ' files. ' + skipped + ' not added.');
        if (wrongType) msg.push(wrongType + ' file(s) not added: this type is not allowed here.');
        setMessage(box, msg.join(' '));
        render(box);
    }

    document.addEventListener('change', function (e) {
        var input = e.target;
        if (!input.classList || !input.classList.contains('mf-input')) return;
        addFiles(input.closest('[data-mf]'), input.files);
    });

    // Drag and drop: drop files on any picker to attach them without the file window.
    function boxFromEvent(e) {
        var box = e.target.closest ? e.target.closest('[data-mf]') : null;
        if (!box || box.closest('.ai-chat')) return null;
        var input = box.querySelector('.mf-input');
        return input && !input.disabled ? box : null;
    }
    function hasFiles(e) {
        return e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') >= 0;
    }
    ['dragenter', 'dragover'].forEach(function (type) {
        document.addEventListener(type, function (e) {
            var box = boxFromEvent(e);
            if (!box || !hasFiles(e)) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            box.classList.add('mf-drag');
        });
    });
    document.addEventListener('dragleave', function (e) {
        var box = boxFromEvent(e);
        if (box && !box.contains(e.relatedTarget)) box.classList.remove('mf-drag');
    });
    document.addEventListener('drop', function (e) {
        var box = boxFromEvent(e);
        if (!box || !hasFiles(e)) return;
        e.preventDefault();
        box.classList.remove('mf-drag');
        addFiles(box, e.dataTransfer.files);
    });

    // Modals reuse one picker: load the saved files of the record being opened.
    window.mfSetExisting = function (box, files) {
        box.setAttribute('data-existing', JSON.stringify(files || []));
        box.querySelectorAll('input[name="remove_attachments[]"]').forEach(function (i) { i.remove(); });
        var input = box.querySelector('.mf-input');
        stores.set(input, new DataTransfer());
        input.value = '';
        setMessage(box, '');
        render(box);
    };

    document.querySelectorAll('[data-mf]').forEach(render);
})();
