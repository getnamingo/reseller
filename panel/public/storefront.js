'use strict';

const filter = document.querySelector('[data-pricing-filter]');
if (filter) {
    const rows = [...document.querySelectorAll('[data-pricing-extension]')];
    const count = document.querySelector('[data-pricing-count]');
    const empty = document.querySelector('[data-pricing-empty]');
    filter.hidden = false;
    filter.addEventListener('input', () => {
        const query = filter.value.trim().toLowerCase().replace(/^\./, '');
        let visible = 0;
        for (const row of rows) {
            row.hidden = !row.dataset.pricingExtension.includes(query);
            if (!row.hidden) visible++;
        }
        count.textContent = `${visible} of ${rows.length} extensions`;
        empty.hidden = visible !== 0;
    });
}

for (const select of document.querySelectorAll('[data-term]')) {
    const amount = select.closest('[data-domain-result]').querySelector('[data-term-price]');
    const update = () => { amount.textContent = select.selectedOptions[0].dataset.price; };
    for (const option of select.options) option.textContent = option.dataset.termLabel;
    select.addEventListener('change', update);
    update();
    amount.hidden = false;
}

const pending = [...document.querySelectorAll('[data-domain-result][data-status="pending"]')];
const labels = {available: 'Available', unavailable: 'Unavailable', unknown: 'Could not confirm availability',
    unsupported: 'Extension unavailable', unpriced: 'Price unavailable'};
const deadline = Date.now() + 95000;
function showStatus(row, status) {
    const badge = row.querySelector('[data-availability]');
    badge.textContent = labels[status];
    badge.classList.remove('bg-blue-lt');
    badge.classList.add(status === 'available' ? 'bg-green-lt' : 'bg-secondary-lt');
    row.dataset.status = status;
    if (status === 'available') {
        row.classList.add('border-success');
        row.querySelector('[data-add-to-cart]').disabled = false;
    }
}

async function pollAvailability() {
    try {
        const response = await fetch('/search?status=1', {cache: 'no-store'});
        if (response.ok) {
            const results = await response.json();
            for (const row of pending) {
                const status = results[row.dataset.domainResult];
                if (row.dataset.status === 'pending' && Object.hasOwn(labels, status)) {
                    if (row.hasAttribute('data-fee-check') && status === 'available') { location.reload(); return; }
                    showStatus(row, status);
                }
            }
        }
    } catch {
        // A temporary connection failure can recover on the next poll.
    }
    const waiting = pending.filter(row => row.dataset.status === 'pending');
    if (waiting.length && Date.now() < deadline) setTimeout(pollAvailability, 2500);
    else waiting.forEach(row => showStatus(row, 'unknown'));
}

if (pending.length) setTimeout(pollAvailability, 1200);
