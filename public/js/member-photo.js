/*
 * The photo area of "Complete profile". A photo from the camera or from a file is shrunk
 * here, then saved at once on its own, so nothing typed in the form below is ever lost.
 * The server checks the file again: nothing here is trusted.
 */
(function () {
    'use strict';

    var box = document.getElementById('cp-photo');
    if (!box) return;

    var LONG_SIDE = 800;
    var CHOOSE_STILL_WORKS = ' You can still use “Choose from phone/computer”.';

    var el = function (id) { return document.getElementById(id); };
    var video = el('cp-video'), shotImage = el('cp-shot'), panel = el('cp-camera'), fileInput = el('cp-file');
    var stream = null, facing = 'environment', shot = null, shotUrl = null, attempt = 0;

    function say(text, bad) {
        var status = el('cp-status');
        status.textContent = text || '';
        status.style.color = bad ? '#b91c1c' : '#15803d';
    }

    // While a photo is on its way, don't let a Save button leave the page and cut it off.
    function busy(on) {
        document.querySelectorAll('.cp-actions button, #cp-take, #cp-choose, #cp-remove, #cp-use, #cp-retake')
            .forEach(function (button) { button.disabled = on; });
    }

    // ── Camera ───────────────────────────────────────────────

    function stopCamera() {
        attempt++; // anything still opening is no longer wanted
        if (stream) stream.getTracks().forEach(function (track) { track.stop(); });
        stream = null;
        video.srcObject = null;
    }

    function closePanel() {
        stopCamera();
        forgetShot();
        panel.hidden = true;
    }

    function forgetShot() {
        if (shotUrl) URL.revokeObjectURL(shotUrl);
        shot = shotUrl = null;
        shotImage.removeAttribute('src');
    }

    function showLive(live) {
        video.hidden = !live;
        shotImage.hidden = live;
        el('cp-live-buttons').hidden = !live;
        el('cp-shot-buttons').hidden = live;
    }

    function problem(error) {
        if (!window.isSecureContext) return 'The camera only works on a secure (https) address.';
        switch (error && error.name) {
            case 'NotAllowedError':
            case 'SecurityError':
                return 'Camera permission was refused. To use it, allow the camera for this site in the browser settings.';
            case 'NotFoundError':
            case 'OverconstrainedError':
                return 'No camera was found on this device.';
            case 'NotReadableError':
            case 'AbortError':
                return 'The camera could not start. Another app may be using it.';
            default:
                return 'This browser could not open the camera.';
        }
    }

    function openCamera() {
        stopCamera();
        forgetShot();
        say('');
        var mine = attempt;

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            panel.hidden = true;
            say(problem(null) + CHOOSE_STILL_WORKS, true);
            return;
        }

        panel.hidden = false;
        showLive(true);

        navigator.mediaDevices.getUserMedia({
            video: { facingMode: { ideal: facing }, width: { ideal: 1280 }, height: { ideal: 960 } },
            audio: false
        }).then(function (opened) {
            if (mine !== attempt) { // cancelled or switched while the browser was asking
                opened.getTracks().forEach(function (track) { track.stop(); });
                return;
            }
            stream = opened;
            video.srcObject = opened;
            // A front camera (or a laptop's) reads naturally when mirrored. The saved photo is not.
            var settings = opened.getVideoTracks()[0].getSettings();
            video.style.transform = settings.facingMode === 'environment' ? '' : 'scaleX(-1)';
            video.play().catch(function () {});
            panel.scrollIntoView({ block: 'nearest' });

            navigator.mediaDevices.enumerateDevices().then(function (devices) {
                el('cp-switch').hidden = devices.filter(function (d) { return d.kind === 'videoinput'; }).length < 2;
            }).catch(function () {});
        }).catch(function (error) {
            if (mine !== attempt) return;
            closePanel();
            say(problem(error) + CHOOSE_STILL_WORKS, true);
        });
    }

    // ── Shrink on the device ─────────────────────────────────

    function shrink(source, width, height) {
        var scale = Math.min(1, LONG_SIDE / Math.max(width, height));
        var canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        var context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(source, 0, 0, canvas.width, canvas.height);

        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (blob) { blob ? resolve(blob) : reject(new Error('empty')); }, 'image/jpeg', 0.85);
        });
    }

    // An <img> applies the camera's "this way up" tag, so what is drawn is already upright.
    function shrinkFile(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var image = new Image();
            image.onload = function () {
                shrink(image, image.naturalWidth, image.naturalHeight).then(resolve, reject);
                URL.revokeObjectURL(url);
            };
            image.onerror = function () {
                URL.revokeObjectURL(url);
                reject(new Error('unreadable'));
            };
            image.src = url;
        });
    }

    // ── Save and remove ──────────────────────────────────────

    function send(method, url, body) {
        return fetch(url, {
            method: method,
            body: body,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            }
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (response.ok) return data;
                if (response.status === 422 && data.errors && data.errors.photo) throw new Error(data.errors.photo[0]);
                if (response.status === 401 || response.status === 419) throw new Error('Your session has expired. Note anything you typed, reload the page and try again.');
                if (response.status === 429) throw new Error('Too many photo changes in one minute. Wait a moment and try again.');
                throw new Error('That did not work. Please try again.');
            });
        }, function () {
            throw new Error('No connection to the server. Please try again.');
        });
    }

    function face(url) {
        var old = el('cp-face');
        var next = document.createElement(url ? 'img' : 'div');
        next.id = 'cp-face';
        next.className = url ? 'cp-face' : 'cp-face cp-face-none';
        if (url) {
            next.src = url;
            next.alt = 'Photo of ' + box.dataset.name;
        } else {
            next.textContent = box.dataset.initial;
        }
        old.replaceWith(next);
        el('cp-remove').hidden = !url;
    }

    function upload(blob) {
        var body = new FormData();
        body.append('photo', blob, 'photo.jpg');
        busy(true);
        say('Saving photo…');

        return send('POST', box.dataset.save, body).then(function (data) {
            face(data.thumb);
            closePanel();
            say(data.message);
        }).catch(function (error) {
            say(error.message, true); // the captured picture stays, to try again
        }).then(function () {
            busy(false);
        });
    }

    el('cp-take').addEventListener('click', openCamera);

    el('cp-choose').addEventListener('click', function () {
        closePanel();
        say('');
        fileInput.click();
    });

    fileInput.addEventListener('change', function () {
        var file = fileInput.files[0];
        if (!file) return;
        fileInput.value = ''; // so the same file can be chosen again

        shrinkFile(file).then(upload, function () {
            say('This browser cannot open that picture. Choose a JPEG or PNG, or use “Take photo”.', true);
        });
    });

    el('cp-switch').addEventListener('click', function () {
        facing = facing === 'environment' ? 'user' : 'environment';
        openCamera();
    });

    el('cp-capture').addEventListener('click', function () {
        if (!video.videoWidth) return; // not showing a picture yet

        shrink(video, video.videoWidth, video.videoHeight).then(function (blob) {
            stopCamera();
            shot = blob;
            shotUrl = URL.createObjectURL(blob);
            shotImage.src = shotUrl;
            showLive(false);
        }, function () {
            say('The picture could not be taken. Please try again.', true);
        });
    });

    el('cp-retake').addEventListener('click', openCamera);
    el('cp-use').addEventListener('click', function () { if (shot) upload(shot); });
    document.querySelectorAll('[data-cp-cancel]').forEach(function (button) {
        button.addEventListener('click', function () { closePanel(); say(''); });
    });

    el('cp-remove').addEventListener('click', function () {
        if (!window.confirm('Remove the photo of ' + box.dataset.name + '?')) return;
        busy(true);
        send('DELETE', box.dataset.remove).then(function (data) {
            face(null);
            say(data.message);
        }).catch(function (error) {
            say(error.message, true);
        }).then(function () {
            busy(false);
        });
    });

    window.addEventListener('pagehide', stopCamera);
})();
