'use strict';

const $ = id => document.getElementById(id);
const inputs = ['search', 'category', 'sort', 'available'];
const dollars = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'});
const money = cents => dollars.format(cents / 100);
let products = [], csrf = '', taxBps = 0, admin = false, busy = false, checkoutKey, toastTimer;
let refreshVersion = 0;
let cart = {};

try { cart = JSON.parse(localStorage.getItem('market-cart')) || {}; } catch {}
if (typeof cart !== 'object' || Array.isArray(cart)) cart = {};

function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (className) node.className = className;
    return node;
}

function button(text, handler, className) {
    const node = element('button', text, className);
    node.type = 'button';
    node.addEventListener('click', handler);
    return node;
}

async function request(action, data) {
    const options = data === undefined ? {} : {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
        body: JSON.stringify(data),
    };

    const response = await fetch('api.php?action=' + action, options);
    const body = await response.json();
    if (!response.ok) throw new Error(body.error || 'Try again in a moment.');
    return body;
}

function toast(message) {
    $('toast').textContent = message;
    $('toast').hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { $('toast').hidden = true; }, 3000);
}

async function refresh() {
    const version = ++refreshVersion;
    const result = await request('catalog');
    if (version !== refreshVersion) return;

    const category = $('category').value;
    products = result.products;
    csrf = result.csrf;
    admin = result.admin;
    taxBps = result.taxBps;

    $('category').replaceChildren(new Option('All genres', ''));
    for (const name of [...new Set(products.map(product => product.category))].sort()) {
        $('category').add(new Option(name, name));
    }
    if (Array.from($('category').options).some(option => option.value === category)) {
        $('category').value = category;
    }

    drawCatalog();
    if (!busy) drawCart();
}

function drawCatalog() {
    const query = $('search').value.toLowerCase().trim();
    const category = $('category').value;
    const sort = $('sort').value;

    const visible = products.filter(p =>
        (!category || p.category === category) &&
        (!$('available').checked || p.stock > 0) &&
        [p.name, p.category, p.description].some(text => text.toLowerCase().includes(query)));

    if (sort === 'ascending') visible.sort((a, b) => a.price - b.price);
    if (sort === 'descending') visible.sort((a, b) => b.price - a.price);
    if (sort === 'name') visible.sort((a, b) => a.name.localeCompare(b.name));

    $('result').textContent = visible.length
        ? visible.length + (visible.length === 1 ? ' book' : ' books')
        : 'No books match your filters.';

    $('products').replaceChildren(...visible.map(p => {
        const card = element('article', undefined, 'product');
        const photo = element('img');
        photo.src = p.image;
        photo.alt = p.name;
        photo.loading = 'lazy';

        const content = element('div', undefined, 'product-body');
        const actions = element('div', undefined, 'pair');
        const add = button(p.stock ? 'Add to cart' : 'Sold out', () => {
            const next = Number(cart[p.id] || 0) + 1;
            if (next > Math.min(p.stock, 999)) return toast('You have reached the available quantity.');
            updateCart(p.id, next);
            toast(p.name + ' added to your cart.');
        });

        add.disabled = !Number(p.stock);
        actions.append(element('strong', money(p.price)), add);
        content.append(
            element('p', p.category, 'category'),
            element('h3', p.name),
            element('p', p.description),
            element('p', p.stock ? p.stock + ' in stock' : 'Out of stock', 'stock'),
            actions
        );
        card.append(photo, content);
        return card;
    }));
}

function updateCart(id, quantity) {
    if (busy) return;
    if (quantity > 0) cart[id] = quantity;
    else delete cart[id];

    checkoutKey = undefined;
    $('receipt').hidden = true;
    $('cart-message').textContent = '';
    try { localStorage.setItem('market-cart', JSON.stringify(cart)); } catch {}
    drawCart();
}

function cartSummary() {
    const lines = Object.entries(cart)
        .filter(([, quantity]) => Number.isInteger(quantity) && quantity > 0)
        .map(([id, quantity]) => ({
            id,
            quantity,
            product: products.find(p => String(p.id) === id),
        }));

    const subtotal = lines.reduce((sum, line) => sum + (line.product?.price || 0) * line.quantity, 0);
    return {lines, subtotal, tax: Math.round(subtotal * taxBps / 10000)};
}

function drawCart() {
    const {lines, subtotal, tax} = cartSummary();
    $('count').textContent = lines.reduce((sum, line) => sum + line.quantity, 0);

    $('cart-items').replaceChildren(...lines.map(({id, quantity, product}) => {
        const row = element('div', undefined, 'line');
        const title = element('div');
        title.append(
            element('strong', product?.name || 'Removed book'),
            element('p', product
                ? money(product.price) + ' each · ' + product.stock + ' in stock'
                : 'No longer available')
        );

        const controls = element('div', undefined, 'pair');
        if (product && product.stock > 0) {
            const input = element('input');
            Object.assign(input, {type: 'number', min: 1, max: Math.min(product.stock, 999), value: quantity});
            input.setAttribute('aria-label', 'Quantity for ' + product.name);
            input.addEventListener('change', () => {
                const selected = Math.max(1, Math.floor(input.valueAsNumber || 1));
                updateCart(id, Math.min(Number(input.max), selected));
            });
            controls.append(input);
        }

        controls.append(button('Remove', () => updateCart(id, 0), 'quiet'));
        row.append(title, controls);
        return row;
    }));

    if (lines.length && lines.every(line => line.product)) {
        $('totals').replaceChildren(
            element('p', 'Subtotal ' + money(subtotal)),
            element('p', 'Tax (' + taxBps / 100 + '%) ' + money(tax)),
            element('strong', 'Total ' + money(subtotal + tax))
        );
    } else {
        $('totals').replaceChildren();
    }

    $('checkout').hidden = !lines.length;
    $('checkout').querySelector('button').disabled = busy ||
        lines.some(line => !line.product || line.quantity > Math.min(999, line.product.stock));

    if (!lines.length && $('receipt').hidden) {
        $('cart-items').append(element('p', 'Your cart is empty.'));
    }
}

$('open-cart').addEventListener('click', () => {
    $('cart-dialog').showModal();
    drawCart();
    refresh().catch(() => {});
});

$('checkout').addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    busy = true;
    const form = event.currentTarget;

    $('cart-message').textContent = '';
    form.querySelector('button').disabled = true;
    const {subtotal, tax} = cartSummary();

    try {
        checkoutKey ??= crypto.randomUUID();
        const data = {
            ...Object.fromEntries(new FormData(form)),
            cart,
            key: checkoutKey,
            expectedTotal: subtotal + tax,
        };

        const receipt = await request('checkout', data);
        cart = {};
        checkoutKey = undefined;
        try { localStorage.removeItem('market-cart'); } catch {}
        form.reset();

        $('receipt').replaceChildren(
            element('h3', 'Order placed'),
            element('p', 'Order reference ' + receipt.id),
            element('strong', money(receipt.total) + ' due on delivery')
        );
        $('receipt').hidden = false;
    } catch (error) {
        $('cart-message').textContent = error.message;
    } finally {
        try { await refresh(); } catch {}
        busy = false;
        drawCart();
    }
});

async function showAdmin() {
    $('login').hidden = admin;
    $('dashboard').hidden = !admin;
    if (!admin) return;

    $('inventory').replaceChildren(...products.map(p => {
        const row = element('div', undefined, 'line');
        const actions = element('div', undefined, 'pair');

        actions.append(
            button('Edit', () => {
                const form = $('product-form');
                for (const key of ['id', 'name', 'category', 'description', 'image', 'stock']) {
                    form.elements[key].value = p[key];
                }
                form.elements.originalStock.value = p.stock;
                form.elements.price.value = (p.price / 100).toFixed(2);
                $('form-title').textContent = 'Edit book';
                $('reset-product').hidden = false;
                form.elements.name.focus();
            }, 'quiet'),
            button('Remove', () => {
                if (window.confirm('Remove ' + p.name + ' from the catalog?')) {
                    adminAction('remove', {id: p.id});
                }
            }, 'quiet')
        );

        row.append(element('strong', p.name + ' · ' + p.stock + ' in stock'), actions);
        return row;
    }));

    const {orders} = await request('orders');
    $('orders').replaceChildren(...orders.map(order => {
        const details = element('details');
        const total = money(Number(order.subtotal) + Number(order.tax));
        details.append(
            element('summary', new Date(order.created_at).toLocaleString() + ' · ' + total),
            element('p', 'Reference ' + order.id),
            element('p', order.name + ' · ' + order.email),
            element('p', order.address),
            element('p', 'Payment due on delivery')
        );

        const list = element('ul');
        for (const item of JSON.parse(order.items)) {
            list.append(element('li', item.quantity + ' × ' + item.name + ' at ' + money(item.price)));
        }
        details.append(list, element('p', order.notified_at ? 'Email accepted by SendGrid' : 'Owner email pending'));
        if (!order.notified_at) {
            details.append(button('Retry email', () => adminAction('retry', {id: order.id}), 'quiet'));
        }

        return details;
    }));

    if (!orders.length) $('orders').append(element('p', 'No orders yet.'));
}

async function adminAction(action, data, done) {
    $('admin-message').textContent = '';
    try {
        await request(action, data);
        if (done) done();
        await refresh();
        await showAdmin();
    } catch (error) {
        $('admin-message').textContent = error.message;
        if (action === 'update') {
            try { await refresh(); await showAdmin(); } catch {}
        }
    }
}

function resetProduct() {
    $('product-form').reset();
    $('product-form').elements.id.value = '';
    $('form-title').textContent = 'Add a book';
    $('reset-product').hidden = true;
}

$('login').addEventListener('submit', event => {
    event.preventDefault();
    const form = event.currentTarget;
    adminAction('login', {password: form.elements.password.value}, () => form.reset());
});

$('logout').addEventListener('click', () => adminAction('logout', {}, () => {
    resetProduct();
    $('orders').replaceChildren();
}));

$('product-form').addEventListener('submit', event => {
    event.preventDefault();
    const data = Object.fromEntries(new FormData(event.currentTarget));
    data.price = Math.round(Number(data.price) * 100);
    adminAction(data.id ? 'update' : 'add', data, resetProduct);
});

$('reset-product').addEventListener('click', resetProduct);

for (const close of document.querySelectorAll('.close')) {
    close.addEventListener('click', () => close.closest('dialog').close());
}
for (const id of inputs) {
    $(id).addEventListener('input', drawCatalog);
}

const adminLink = new URLSearchParams(window.location.search).get('admin') === '1';

refresh().catch(() => {
    $('result').textContent = 'The catalog is unavailable. Retrying shortly.';
}).then(async () => {
    if (!adminLink) return;
    $('admin-dialog').showModal();
    try {
        await showAdmin();
    } catch (error) {
        $('admin-message').textContent = error.message;
    }
});

setInterval(() => {
    if (!document.hidden && !busy && document.activeElement?.type !== 'number') {
        refresh().catch(() => {});
    }
}, 12000);