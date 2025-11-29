// signature.js - gestion du canvas de signature

let canvas, ctx;
let drawing = false;
let lastX = 0;
let lastY = 0;

function initSignaturePad() {
    canvas = document.getElementById('signature-pad');
    if (!canvas) return;

    ctx = canvas.getContext('2d');

    const rect = canvas.getBoundingClientRect();
    canvas.width  = rect.width;
    canvas.height = 180;

    ctx.lineWidth   = 2;
    ctx.lineCap     = 'round';
    ctx.strokeStyle = '#000';

    canvas.addEventListener('mousedown', startDrawMouse);
    canvas.addEventListener('mousemove', drawMouse);
    canvas.addEventListener('mouseup', endDraw);
    canvas.addEventListener('mouseleave', endDraw);

    canvas.addEventListener('touchstart', startDrawTouch, { passive: false });
    canvas.addEventListener('touchmove', drawTouch, { passive: false });
    canvas.addEventListener('touchend', endDrawTouch);
    canvas.addEventListener('touchcancel', endDrawTouch);

    const clearBtn = document.getElementById('btn-clear-signature');
    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            clearSignature();
        });
    }

    const form = document.getElementById('signature-form');
    if (form) {
        form.addEventListener('submit', function (e) {
            if (!canvas) return;
            const dataUrl = canvas.toDataURL('image/png');
            if (!dataUrl || dataUrl.indexOf('data:image/png') !== 0) {
                alert('Signature vide ou invalide. Veuillez signer.');
                e.preventDefault();
                return;
            }
            const hidden = document.getElementById('signature_data');
            if (hidden) {
                hidden.value = dataUrl;
            }
        });
    }
}

function getMousePos(e) {
    const rect = canvas.getBoundingClientRect();
    return {
        x: e.clientX - rect.left,
        y: e.clientY - rect.top
    };
}

function startDrawMouse(e) {
    drawing = true;
    const pos = getMousePos(e);
    lastX = pos.x;
    lastY = pos.y;
}

function drawMouse(e) {
    if (!drawing) return;
    e.preventDefault();
    const pos = getMousePos(e);
    ctx.beginPath();
    ctx.moveTo(lastX, lastY);
    ctx.lineTo(pos.x, pos.y);
    ctx.stroke();
    lastX = pos.x;
    lastY = pos.y;
}

function endDraw() {
    drawing = false;
}

function startDrawTouch(e) {
    e.preventDefault();
    if (e.touches.length > 0) {
        const touch = e.touches[0];
        const rect  = canvas.getBoundingClientRect();
        lastX = touch.clientX - rect.left;
        lastY = touch.clientY - rect.top;
        drawing = true;
    }
}

function drawTouch(e) {
    if (!drawing) return;
    e.preventDefault();
    if (e.touches.length > 0) {
        const touch = e.touches[0];
        const rect  = canvas.getBoundingClientRect();
        const x = touch.clientX - rect.left;
        const y = touch.clientY - rect.top;
        ctx.beginPath();
        ctx.moveTo(lastX, lastY);
        ctx.lineTo(x, y);
        ctx.stroke();
        lastX = x;
        lastY = y;
    }
}

function endDrawTouch(e) {
    e.preventDefault();
    drawing = false;
}

function clearSignature() {
    if (!canvas || !ctx) return;
    ctx.clearRect(0, 0, canvas.width, canvas.height);
}

window.addEventListener('load', initSignaturePad);
