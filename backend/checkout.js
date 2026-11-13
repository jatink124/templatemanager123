const { createHmac, randomUUID, timingSafeEqual } = require('node:crypto');

class CheckoutError extends Error {
    constructor(message, statusCode = 400) {
        super(message);
        this.name = 'CheckoutError';
        this.statusCode = statusCode;
    }
}

function validateTemplateIds(input) {
    if (!input || typeof input !== 'object' || Array.isArray(input)
        || !Array.isArray(input.templateIds)
        || input.templateIds.length < 1 || input.templateIds.length > 50) {
        throw new CheckoutError('Select between 1 and 50 templates to check out');
    }

    const ids = input.templateIds.map((id) => {
        if (typeof id !== 'string' || !id.trim() || id.trim().length > 128) {
            throw new CheckoutError('Invalid template in cart');
        }
        return id.trim();
    });
    return [...new Set(ids)];
}

function createOrderItems(templateIds, templates) {
    if (!Array.isArray(templates)) {
        throw new CheckoutError('Templates are temporarily unavailable', 503);
    }

    return templateIds.map((templateId) => {
        const template = templates.find((item) => item && String(item.id) === templateId
            && item.status === 'Published');
        if (!template) throw new CheckoutError('A template in your cart is no longer available', 409);

        const price = Number(template.price);
        const unitAmount = Math.round(price * 100);
        if (!Number.isFinite(price) || price < 0 || !Number.isSafeInteger(unitAmount)) {
            throw new CheckoutError(`"${template.title || 'A template'}" has an invalid price`, 409);
        }

        return {
            templateId,
            title: String(template.title || 'Untitled template').slice(0, 200),
            unitAmount,
            currency: 'usd'
        };
    });
}

function createPendingOrder(orderId, customer, items) {
    return {
        id: orderId || randomUUID(),
        customerId: customer.id,
        customerName: customer.name,
        email: customer.email,
        items,
        amount: items.reduce((total, item) => total + item.unitAmount, 0),
        currency: 'usd',
        status: 'Pending',
        createdAt: new Date().toISOString()
    };
}

function createCheckoutParameters(order, baseUrl) {
    const params = new URLSearchParams();
    params.set('mode', 'payment');
    params.set('success_url', `${baseUrl}/index.html?checkout=success&session_id={CHECKOUT_SESSION_ID}`);
    params.set('cancel_url', `${baseUrl}/index.html?checkout=cancel`);
    params.set('customer_email', order.email);
    params.set('client_reference_id', order.customerId);
    params.set('metadata[orderId]', order.id);
    params.set('metadata[customerId]', order.customerId);
    params.set('payment_method_types[0]', 'card');

    order.items.forEach((item, index) => {
        params.set(`line_items[${index}][price_data][currency]`, item.currency);
        params.set(`line_items[${index}][price_data][unit_amount]`, String(item.unitAmount));
        params.set(`line_items[${index}][price_data][product_data][name]`, item.title);
        params.set(`line_items[${index}][quantity]`, '1');
    });
    return params;
}

function verifyWebhookSignature(rawBody, signatureHeader, secret, now = Date.now()) {
    if (!Buffer.isBuffer(rawBody) || typeof signatureHeader !== 'string'
        || typeof secret !== 'string' || !secret) return false;

    const parts = signatureHeader.split(',').map((part) => part.split('=', 2));
    const timestamp = parts.find(([key]) => key === 't')?.[1];
    const signatures = parts.filter(([key]) => key === 'v1').map(([, value]) => value);
    if (!timestamp || !/^\d+$/.test(timestamp) || !signatures.length
        || Math.abs(Math.floor(now / 1000) - Number(timestamp)) > 300) return false;

    const expected = createHmac('sha256', secret)
        .update(`${timestamp}.`)
        .update(rawBody)
        .digest();
    return signatures.some((signature) => {
        if (!/^[a-f0-9]{64}$/i.test(signature)) return false;
        const actual = Buffer.from(signature, 'hex');
        return actual.length === expected.length && timingSafeEqual(actual, expected);
    });
}

function isSuccessfulCheckout(session) {
    return session && session.status === 'complete'
        && (session.payment_status === 'paid' || session.payment_status === 'no_payment_required');
}

function completeOrder(order, session) {
    if (!order || !session || session.metadata?.orderId !== order.id
        || session.metadata?.customerId !== order.customerId
        || !isSuccessfulCheckout(session)) {
        throw new CheckoutError('Checkout payment has not been confirmed', 409);
    }

    return {
        ...order,
        status: 'Completed',
        stripeSessionId: session.id,
        paymentIntentId: typeof session.payment_intent === 'string'
            ? session.payment_intent
            : session.payment_intent?.id || '',
        amount: Number.isSafeInteger(session.amount_total) ? session.amount_total : order.amount,
        currency: typeof session.currency === 'string' ? session.currency : order.currency,
        email: session.customer_details?.email || order.email,
        completedAt: new Date().toISOString()
    };
}

function createSales(order) {
    return order.items.map((item) => ({
        id: `stripe_${order.id}_${item.templateId}`,
        orderId: order.id,
        templateId: item.templateId,
        title: item.title,
        buyer: order.customerName || 'Customer',
        email: order.email,
        amount: item.unitAmount / 100,
        status: 'Completed',
        date: order.completedAt
    }));
}

module.exports = {
    CheckoutError,
    validateTemplateIds,
    createOrderItems,
    createPendingOrder,
    createCheckoutParameters,
    verifyWebhookSignature,
    isSuccessfulCheckout,
    completeOrder,
    createSales
};
