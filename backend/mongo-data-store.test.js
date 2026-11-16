const test = require('node:test');
const assert = require('node:assert/strict');
const { Readable } = require('node:stream');
const MongoDataStore = require('./mongo-data-store');

function createStore(templates) {
    const templateFile = { filename: 'cm_templates', _id: 'templates' };
    const cursor = (files) => {
        const result = {
            sort() {
                return result;
            },
            async toArray() {
                return files;
            }
        };
        return result;
    };

    const store = new MongoDataStore('mongodb://localhost/test');
    store.bucket = {
        find(query = {}) {
            return cursor(query.filename === undefined || query.filename === 'cm_templates'
                ? [templateFile]
                : []);
        },
        openDownloadStream() {
            return Readable.from([Buffer.from(JSON.stringify(templates))]);
        }
    };
    return store;
}

test('Mongo-backed local previews retain app metadata and serve embedded app files', async () => {
    const store = createStore([{
        id: 'template-1',
        status: 'Published',
        appData: { 'nested/index.html': '<h1>Preview</h1>' }
    }]);
    const chunks = [];
    const response = {
        type() {},
        write(chunk) {
            chunks.push(Buffer.from(chunk));
            return true;
        },
        end(chunk = '') {
            if (chunk) chunks.push(Buffer.from(chunk));
        }
    };

    await store.sendAll(response, new Set(['cm_templates']));
    const publicData = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    assert.equal(publicData.cm_templates[0].hasAppData, true);
    assert.equal(Object.hasOwn(publicData.cm_templates[0], 'appData'), false);

    const asset = await store.getTemplateAsset('template-1', 'index.html');
    assert.equal(asset.contentType, 'text/html; charset=utf-8');
    assert.equal(asset.body.toString('utf8'), '<h1>Preview</h1>');
});

test('admin data responses exclude binary template assets', async () => {
    const files = [
        { filename: 'cm_templates', _id: 'templates' },
        { filename: 'cm_categories', _id: 'categories' },
        { filename: 'template-assets/template-1/image', _id: 'image' }
    ];
    const contents = new Map([
        ['templates', Buffer.from(JSON.stringify([{ id: 'template-1', status: 'Published' }]))],
        ['categories', Buffer.from(JSON.stringify([{ id: 'category-1', name: 'Web' }]))],
        ['image', Buffer.from([0x89, 0x50, 0x4e, 0x47])]
    ]);
    const store = new MongoDataStore('mongodb://localhost/test');
    store.bucket = {
        find() {
            const result = {
                sort() {
                    return result;
                },
                async toArray() {
                    return files;
                }
            };
            return result;
        },
        openDownloadStream(id) {
            return Readable.from([contents.get(id)]);
        }
    };
    const chunks = [];
    const response = {
        type() {},
        write(chunk) {
            chunks.push(Buffer.from(chunk));
            return true;
        },
        end(chunk = '') {
            if (chunk) chunks.push(Buffer.from(chunk));
        }
    };

    await store.sendAll(response);
    const data = JSON.parse(Buffer.concat(chunks).toString('utf8'));

    assert.deepEqual(Object.keys(data).sort(), ['cm_categories', 'cm_templates']);
});
