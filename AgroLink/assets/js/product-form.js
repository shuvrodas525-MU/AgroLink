// =====================================================
// Add Product form: live preview and image size check
// =====================================================

document.addEventListener('DOMContentLoaded', function () {
    var nameInput   = document.getElementById('name');
    var priceInput  = document.getElementById('price');
    var unitSelect  = document.getElementById('unit');
    var imageInput  = document.getElementById('image');
    var uploadBox   = document.getElementById('uploadBox');
    var uploadImg   = document.getElementById('uploadImg');
    var imageHint   = document.getElementById('imageHint');
    var previewImg  = document.getElementById('previewImg');
    var previewName = document.getElementById('previewName');
    var previewMeta = document.getElementById('previewMeta');

    var MAX_SIZE = 2 * 1024 * 1024;   // 2 MB
    var TAKA = '\u09F3';              // Taka currency sign
        var STATUS = previewMeta.getAttribute('data-status') || 'Pending';

    // Update the preview text from the form fields
    function updateText() {
        var name  = nameInput.value.trim();
        var price = priceInput.value.trim();

        previewName.textContent = name !== '' ? name : 'Product name';
        previewMeta.textContent = (price !== '' ? TAKA + price : TAKA + '0')
            + ' / ' + unitSelect.value + ' \u00B7 ' + STATUS;
    }

    nameInput.addEventListener('input', updateText);
    priceInput.addEventListener('input', updateText);
    unitSelect.addEventListener('change', updateText);

    // Show the chosen image in the upload box and in the preview
    imageInput.addEventListener('change', function () {
        var file = imageInput.files[0];
        if (!file) {
            return;
        }

        if (file.size > MAX_SIZE) {
            imageHint.textContent = 'This image is larger than 2 MB. Please choose a smaller one.';
            imageHint.classList.add('text-danger');
            imageInput.value = '';
            return;
        }

        imageHint.textContent = 'JPG or PNG, up to 2 MB.';
        imageHint.classList.remove('text-danger');

        var url = URL.createObjectURL(file);
        uploadImg.src = url;
        uploadBox.classList.add('has-image');
        previewImg.src = url;
    });

    updateText();
});