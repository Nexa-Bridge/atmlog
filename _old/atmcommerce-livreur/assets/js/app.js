/**
 * app.js - Interface livreur
 * - Gestion du canvas de signature
 * - Fonctions clearSignature() et submitSignature()
 */

let sigCanvas = null;
let sigCtx = null;
let sigDrawing = false;
let sigLastX = 0;
let sigLastY = 0;

document.addEventListener('DOMContentLoaded', function () {
    // Initialiser le canvas de signature s'il existe sur la page
    sigCanvas = document.getElementById('signature-pad');
    if (!sigCanvas) {
        return; // page index/mes_colis : rien à faire
    }

    sigCtx = sigCanvas.getContext('2d');

    // Taille du canvas adaptée au conteneur
    resizeSignatureCanvas();

    sigCtx.lineWidth = 2;
    sigCtx.lineCap = 'round';
    sigCtx.strokeStyle = '#000';

    // SOURIS
    sigCanvas.addEventListener('mousedown', startDrawMouse);
    sigCanvas.addEventListener('mousemove', drawMouse);
    sigCanvas.addEventListener('mouseup', endDraw);
    sigCanvas.addEventListener('mouseleave', endDraw);

    // TOUCH
    sigCanvas.addEventListener('touchstart', startDrawTouch, { passive: false });
    sigCanvas.addEventListener('touchmove', drawTouch, { passive: false });
    sigCanvas.addEventListener('touchend', endDrawTouch);
    sigCanvas.addEventListener('touchcancel', endDrawTouch);

    // Recalculer la taille si rotation mobile / resize
    window.addEventListener('resize', function () {
        resizeSignatureCanvas(true);
    });
});

/**
 * Ajuste la taille du canvas à son conteneur
 * @param {boolean} keepContent - si true, on tente de garder le contenu (simple)
 */
function resizeSignatureCanvas(keepContent = false) {
    if (!sigCanvas || !sigCtx) return;

    let oldImage = null;
    if (keepContent) {
        oldImage = sigCtx.getImageData(0, 0, sigCanvas.width, sigCanvas.height);
    }

    const rect = sigCanvas.getBoundingClientRect();
    sigCanvas.width = rect.width;
    sigCanvas.height = 200; // hauteur fixe confortable

    if (oldImage) {
        // On recolle l'image en haut à gauche (simple, pas de mise à l'échelle)
        sigCtx.putImageData(oldImage, 0, 0);
    }
}

/* ========= FONCTIONS SOURIS ========= */
function getMousePos(e) {
    const rect = sigCanvas.getBoundingClientRect();
    return {
        x: e.clientX - rect.left,
        y: e.clientY - rect.top
    };
}

function startDrawMouse(e) {
    e.preventDefault();
    const pos = getMousePos(e);
    sigDrawing = true;
    sigLastX = pos.x;
    sigLastY = pos.y;
}

function drawMouse(e) {
    if (!sigDrawing) return;
    e.preventDefault();
    const pos = getMousePos(e);
    sigCtx.beginPath();
    sigCtx.moveTo(sigLastX, sigLastY);
    sigCtx.lineTo(pos.x, pos.y);
    sigCtx.stroke();
    sigLastX = pos.x;
    sigLastY = pos.y;
}

/* ========= FONCTIONS TOUCH ========= */
function startDrawTouch(e) {
    e.preventDefault();
    if (e.touches.length > 0) {
        const touch = e.touches[0];
        const rect = sigCanvas.getBoundingClientRect();
        sigLastX = touch.clientX - rect.left;
        sigLastY = touch.clientY - rect.top;
        sigDrawing = true;
    }
}

function drawTouch(e) {
    if (!sigDrawing) return;
    e.preventDefault();
    if (e.touches.length > 0) {
        const touch = e.touches[0];
        const rect = sigCanvas.getBoundingClientRect();
        const x = touch.clientX - rect.left;
        const y = touch.clientY - rect.top;

        sigCtx.beginPath();
        sigCtx.moveTo(sigLastX, sigLastY);
        sigCtx.lineTo(x, y);
        sigCtx.stroke();
        sigLastX = x;
        sigLastY = y;
    }
}

function endDraw() {
    sigDrawing = false;
}

function endDrawTouch(e) {
    e.preventDefault();
    sigDrawing = false;
}

/* ========= FONCTIONS GLOBALES APPELÉES PAR livreur.php ========= */

/**
 * Efface le canvas de signature
 * Appelé par le bouton : onclick="clearSignature();"
 */
function clearSignature() {
    if (!sigCanvas || !sigCtx) return;
    sigCtx.clearRect(0, 0, sigCanvas.width, sigCanvas.height);
}

/**
 * Avant submit du formulaire de signature :
 * - convertit le canvas en base64
 * - le met dans l'input hidden #signature_data
 * Retourne false si signature vide/invalide.
 * Appelé par : onsubmit="return submitSignature();"
 */
function submitSignature() {
    if (!sigCanvas) return false;
    const dataUrl = sigCanvas.toDataURL('image/png');

    if (!dataUrl || dataUrl.indexOf('data:image/png') !== 0) {
        alert('Signature vide ou invalide. Veuillez signer avant de valider.');
        return false;
    }

    const hiddenField = document.getElementById('signature_data');
    if (!hiddenField) {
        alert('Champ de signature manquant. Contactez l’administrateur.');
        return false;
    }

    hiddenField.value = dataUrl;
    return true;
}
