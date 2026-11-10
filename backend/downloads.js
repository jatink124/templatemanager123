const { randomUUID } = require('node:crypto');

class DownloadValidationError extends Error {
    constructor(message, statusCode = 400) {
        super(message);
        this.name = 'DownloadValidationError';
        this.statusCode = statusCode;
    }
}

function createDownload(template) {
    if (!template || template.status !== 'Published') {
        throw new DownloadValidationError('Template not found', 404);
    }

    return {
        id: `download_${randomUUID()}`,
        templateId: String(template.id),
        templateTitle: String(template.title || 'Untitled template'),
        createdAt: new Date().toISOString()
    };
}

module.exports = { createDownload, DownloadValidationError };
