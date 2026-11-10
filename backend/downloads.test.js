const test = require('node:test');
const assert = require('node:assert/strict');
const { createDownload, DownloadValidationError } = require('./downloads');

test('download records contain template metadata and a timestamp', () => {
    const download = createDownload({ id: 'template-1', title: 'Landing Page', status: 'Published' });

    assert.match(download.id, /^download_[0-9a-f-]{36}$/);
    assert.equal(download.templateId, 'template-1');
    assert.equal(download.templateTitle, 'Landing Page');
    assert.equal(Number.isNaN(Date.parse(download.createdAt)), false);
});

test('downloads are only recorded for published templates', () => {
    assert.throws(
        () => createDownload({ id: 'template-1', status: 'Draft' }),
        (error) => error instanceof DownloadValidationError && error.statusCode === 404
    );
    assert.throws(
        () => createDownload(null),
        (error) => error instanceof DownloadValidationError && error.statusCode === 404
    );
});
