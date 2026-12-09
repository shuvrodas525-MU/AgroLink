// =====================================================
// Product details: quantity buttons and live total
// =====================================================

document.addEventListener('DOMContentLoaded', function () {
    var box = document.getElementById('orderBox');
    if (!box) {
        return;   // the order box is shown to buyers only
    }

    var price   = parseFloat(box.dataset.price);
    var minQty  = parseFloat(box.dataset.min);
    var maxQty  = parseFloat(box.dataset.max);
    var input   = document.getElementById('quantity');
    var totalEl = document.getElementById('orderTotal');
    var TAKA    = '\u09F3';   // Taka currency sign

    // Keep the quantity between the minimum order and the available stock
    function clamp(value) {
        if (isNaN(value)) {
            value = minQty;
        }
        value = Math.max(minQty, Math.min(maxQty, value));
        return Math.round(value * 100) / 100;
    }

    function updateTotal() {
        var qty = parseFloat(input.value);
        if (isNaN(qty)) {
            qty = 0;
        }
        var total = qty * price;
        totalEl.textContent = TAKA + ' ' + total.toLocaleString('en-US', { maximumFractionDigits: 2 });
    }

    document.getElementById('qtyMinus').addEventListener('click', function () {
        input.value = clamp((parseFloat(input.value) || minQty) - 1);
        updateTotal();
    });

    document.getElementById('qtyPlus').addEventListener('click', function () {
        input.value = clamp((parseFloat(input.value) || minQty) + 1);
        updateTotal();
    });

    input.addEventListener('input', updateTotal);

    input.addEventListener('change', function () {
        input.value = clamp(parseFloat(input.value));
        updateTotal();
    });

    updateTotal();
});