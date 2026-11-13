const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const {
    CheckoutError,
    validateTemplateIds,
    createOrderItems,
    createPendingOrder,
    createCheckoutParameters,
    verifyWebhookSignature,
    isSuccessfulCheckout,
    completeOrder,
    createSales
} = require('./checkout');

const templates = [
    { id: 'template-1', title: 'Landing Page', price: 19.99, status: 'Published' },
    { id: 'template-2', title: 'Free Portfolio', price: 0, status: 'Published' },
    { id: 'draft', title: 'Draft', price: 10, status: 'Draft' }
];
const customer = { id: 'customer-1', name: 'Casey', email: 'casey@example.com' };

test('checkout validates cart IDs and removes duplicates', () => {
    assert.deepEqual(validateTemplateIds({ templateIds: ['template-1', 'template-1'] }), ['template-1']);
    assert.throws(() => validateTemplateIds({ templateIds: [] }), CheckoutError);
    assert.throws(() => validateTemplateIds({ templateIds: [''] }), CheckoutError);
});

test('checkout snapshots only published template prices from the server', () => {
    assert.deepEqual(createOrderItems(['template-1', 'template-2'], templates), [
        { templateId: 'template-1', title: 'Landing Page', unitAmount: 1999, currency: 'usd' },
        { templateId: 'template-2', title: 'Free Portfolio', unitAmount: 0, currency: 'usd' }
    ]);
    assert.throws(() => createOrderItems(['draft'], templates), (error) =>
        error instanceof CheckoutError && error.statusCode === 409);
});

test('Stripe Checkout parameters contain the authoritative order and redirect URLs', () => {
    const order = createPendingOrder('order-1', customer, createOrderItems(['template-1'], templates));
    const params = createCheckoutParameters(order, 'https://market.example');

    assert.equal(params.get('mode'), 'payment');
    assert.equal(params.get('line_items[0][price_data][unit_amount]'), '1999');
    assert.equal(params.get('line_items[0][price_data][product_data][name]'), 'Landing Page');
    assert.equal(params.get('metadata[orderId]'), 'order-1');
    assert.equal(params.get('success_url'), 'https://market.example/index.html?checkout=success&session_id={CHECKOUT_SESSION_ID}');
});

test('Stripe webhook signatures are verified against the raw body and timestamp', () => {
    const body = Buffer.from('{"type":"checkout.session.completed"}');
    const timestamp = Math.floor(Date.now() / 1000);
    const signature = crypto.createHmac('sha256', 'whsec_test')
        .update(`${timestamp}.`)
        .update(body)
        .digest('hex');
    const header = `t=${timestamp},v1=${signature}`;

    assert.equal(verifyWebhookSignature(body, header, 'whsec_test'), true);
    assert.equal(verifyWebhookSignature(Buffer.from('tampered'), header, 'whsec_test'), false);
    assert.equal(verifyWebhookSignature(body, header, 'wrong-secret'), false);
    assert.equal(verifyWebhookSignature(body, `t=${timestamp - 301},v1=${signature}`, 'whsec_test'), false);
});

test('orders complete only after Stripe confirms payment and produce idempotent sale IDs', () => {
    const order = createPendingOrder('order-1', customer, createOrderItems(['template-1'], templates));
    const session = {
        id: 'cs_test_1',
        status: 'complete',
        payment_status: 'paid',
        payment_intent: 'pi_test_1',
        amount_total: 1999,
        currency: 'usd',
        metadata: { orderId: order.id, customerId: customer.id },
        customer_details: { email: customer.email }
    };

    assert.equal(isSuccessfulCheckout(session), true);
    const completed = completeOrder(order, session);
    assert.equal(completed.status, 'Completed');
    assert.equal(completed.stripeSessionId, session.id);
    assert.deepEqual(createSales(completed).map((sale) => sale.id), ['stripe_order-1_template-1']);
    assert.throws(() => completeOrder(order, { ...session, payment_status: 'unpaid' }), CheckoutError);
});
