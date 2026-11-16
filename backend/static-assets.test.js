const test = require('node:test');
const assert = require('node:assert/strict');
const {
    imageExtension,
    normalizeAppAssetPath,
    safeStaticFilePath,
    staticAssetUrl,
    staticImageDataUriUrl,
    templateAssetKey
} = require('./static-assets');

test('template asset keys are stable and path-safe', () => {
    const key = templateAssetKey('template/one');
    assert.equal(key, templateAssetKey('template/one'));
    assert.equal(key, Buffer.from('template/one', 'utf8').toString('hex'));
});

test('static asset URLs encode each path segment', () => {
    assert.equal(
        staticAssetUrl('abc123', 'gallery/one screen.png'),
        '/api/assets/static/templates/abc123/gallery/one%20screen.png'
    );
});

test('data URI images become compact static asset URLs', () => {
    assert.equal(
        staticImageDataUriUrl('abc123', 'gallery/0', 'data:image/png;base64,AAAA'),
        '/api/assets/static/templates/abc123/gallery/0.png'
    );
    assert.equal(
        staticImageDataUriUrl('abc123', 'cover', 'https://example.test/cover.png'),
        'https://example.test/cover.png'
    );
});

test('app paths decode stored URL encoding and reject traversal', () => {
    assert.equal(normalizeAppAssetPath('assets%2Fimages%2Fcover.png'), 'assets/images/cover.png');
    assert.throws(() => normalizeAppAssetPath('..%2Fsecret.txt'), /Unsafe template asset path/);
});

test('image extensions come from the image MIME type', () => {
    assert.equal(imageExtension('image/jpeg'), '.jpg');
    assert.throws(() => imageExtension('application/octet-stream'), /Unsupported image content type/);
});

test('static file paths cannot escape the template asset root', () => {
    assert.throws(() => safeStaticFilePath('C:\\assets', 'key', '..\\secret.png'));
    assert.throws(() => safeStaticFilePath('C:\\assets', '..', 'secret.png'));
});
