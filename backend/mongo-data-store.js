const { MongoClient, GridFSBucket } = require('mongodb');
const { once } = require('node:events');
const path = require('node:path');

class MongoDataStore {
    constructor(uri, databaseName = 'codemarket') {
        this.client = new MongoClient(uri);
        this.databaseName = databaseName;
        this.bucket = null;
    }

    async connect() {
        await this.client.connect();
        this.bucket = new GridFSBucket(this.client.db(this.databaseName), {
            bucketName: 'app_data'
        });
    }

    async sendAll(res, allowedKeys = null) {
        const files = await this.bucket.find().sort({ uploadDate: 1 }).toArray();
        const latestByKey = new Map();
        for (const file of files) latestByKey.set(file.filename, file);

        res.type('application/json');
        res.write('{');
        let first = true;

        for (const [key, file] of latestByKey) {
            if (key === 'cm_customers' || key.startsWith('template-assets/')) continue;
            if (allowedKeys && !allowedKeys.has(key)) continue;
            if (!first) res.write(',');
            first = false;
            res.write(`${JSON.stringify(key)}:`);

            if (allowedKeys && key === 'cm_templates') {
                const chunks = [];
                for await (const chunk of this.bucket.openDownloadStream(file._id)) {
                    chunks.push(chunk);
                }
                const templates = JSON.parse(Buffer.concat(chunks).toString('utf8'));
                const publicTemplates = Array.isArray(templates)
                    ? templates
                        .filter((template) => template && template.status === 'Published')
                        .map((template) => {
                            const { appData, sales, views, ...publicTemplate } = template;
                            const hasAppFiles = appData &&
                                typeof appData === 'object' &&
                                !Array.isArray(appData) &&
                                Object.keys(appData).length > 0;
                            return {
                                ...publicTemplate,
                                hasAppData: publicTemplate.hasAppData === true || Boolean(hasAppFiles)
                            };
                        })
                    : templates;
                res.write(JSON.stringify(publicTemplates));
                continue;
            }

            for await (const chunk of this.bucket.openDownloadStream(file._id)) {
                if (!res.write(chunk)) await once(res, 'drain');
            }
        }

        res.end('}');
    }

    async write(key, value) {
        const upload = this.bucket.openUploadStream(key);
        const completed = new Promise((resolve, reject) => {
            upload.once('finish', resolve);
            upload.once('error', reject);
        });

        upload.end(JSON.stringify(value));
        await completed;

        const previousFiles = await this.bucket.find({
            filename: key,
            _id: { $ne: upload.id }
        }).toArray();
        await Promise.all(previousFiles.map((file) => this.bucket.delete(file._id)));
    }

    async read(key) {
        const files = await this.bucket.find({ filename: key }).sort({ uploadDate: -1 }).toArray();
        if (!files.length) return null;

        const chunks = [];
        for await (const chunk of this.bucket.openDownloadStream(files[0]._id)) {
            chunks.push(chunk);
        }
        return JSON.parse(Buffer.concat(chunks).toString('utf8'));
    }

    async append(key, value) {
        const current = await this.read(key);
        await this.write(key, [value, ...(Array.isArray(current) ? current : [])]);
    }

    async getTemplateAsset(templateId, assetPath) {
        const assetPrefix = `template-assets/${encodeURIComponent(templateId)}/app/`;
        const filenames = new Set([
            `${assetPrefix}${encodeURIComponent(assetPath)}`,
            `${assetPrefix}${assetPath}`,
            `${assetPrefix}${assetPath.split('/').map(encodeURIComponent).join('/')}`
        ]);

        for (const filename of filenames) {
            const files = await this.bucket.find({ filename }).sort({ uploadDate: -1 }).toArray();
            if (!files.length) continue;

            const file = files[0];
            const chunks = [];
            for await (const chunk of this.bucket.openDownloadStream(file._id)) {
                chunks.push(chunk);
            }

            return {
                contentType: file.metadata?.contentType || 'application/octet-stream',
                body: Buffer.concat(chunks)
            };
        }

        const templates = await this.read('cm_templates');
        const template = Array.isArray(templates)
            ? templates.find((item) => String(item.id) === templateId)
            : null;
        const appData = template && template.appData;
        if (!appData || typeof appData !== 'object' || Array.isArray(appData)) return null;

        let storedPath = assetPath;
        if (!Object.prototype.hasOwnProperty.call(appData, storedPath)) {
            const basename = path.posix.basename(assetPath.replace(/\\/g, '/'));
            const matches = Object.keys(appData).filter((filePath) =>
                path.posix.basename(filePath.replace(/\\/g, '/')) === basename
            );
            if (matches.length !== 1) return null;
            [storedPath] = matches;
        }

        const contents = appData[storedPath];
        if (typeof contents !== 'string') return null;

        const embeddedAsset = contents.match(/^data:([^;,]+);base64,([\s\S]*)$/);
        const extension = path.posix.extname(storedPath).toLowerCase();
        const contentType = ({
            '.css': 'text/css; charset=utf-8',
            '.html': 'text/html; charset=utf-8',
            '.htm': 'text/html; charset=utf-8',
            '.js': 'text/javascript; charset=utf-8',
            '.json': 'application/json; charset=utf-8',
            '.svg': 'image/svg+xml',
            '.txt': 'text/plain; charset=utf-8',
            '.xml': 'application/xml'
        })[extension] || 'application/octet-stream';

        return {
            contentType: embeddedAsset ? embeddedAsset[1] : contentType,
            body: embeddedAsset
                ? Buffer.from(embeddedAsset[2], 'base64')
                : Buffer.from(contents)
        };
    }

    async getTemplateMedia(templateId, assetPath) {
        const filename = `template-assets/${encodeURIComponent(templateId)}/${assetPath}`;
        const files = await this.bucket.find({ filename }).sort({ uploadDate: -1 }).toArray();
        if (!files.length) return null;

        const file = files[0];
        const chunks = [];
        for await (const chunk of this.bucket.openDownloadStream(file._id)) {
            chunks.push(chunk);
        }

        return {
            contentType: file.metadata?.contentType || 'application/octet-stream',
            body: Buffer.concat(chunks)
        };
    }

    async close() {
        await this.client.close();
    }
}

module.exports = MongoDataStore;