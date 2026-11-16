const fs = require('node:fs/promises');
const path = require('node:path');
const dns = require('node:dns');
const { GridFSBucket, MongoClient } = require('mongodb');
const imageContentType = require('./image-content-type');
const {
    imageExtension,
    normalizeAppAssetPath,
    safeStaticFilePath,
    staticAssetUrl,
    templateAssetKey
} = require('./static-assets');

const databaseName = process.env.MONGODB_DATABASE || 'codemarket';
const staticRoot = path.join(__dirname, '..', 'frontend', 'public', 'assets', 'static', 'templates');
const bucketName = 'app_data';

if (process.env.MONGODB_DNS_SERVERS) {
    dns.setServers(process.env.MONGODB_DNS_SERVERS.split(',').map((server) => server.trim()));
}

function parseDataUri(value) {
    const match = typeof value === 'string'
        ? value.match(/^data:([^,]+),([\s\S]*)$/i)
        : null;
    if (!match) return null;
    const metadata = match[1].split(';');
    const isBase64 = metadata.slice(1).some((part) => part.toLowerCase() === 'base64');
    return {
        contentType: metadata[0],
        contents: isBase64
            ? Buffer.from(match[2], 'base64')
            : Buffer.from(decodeURIComponent(match[2]))
    };
}

async function readFile(bucket, file) {
    const chunks = [];
    for await (const chunk of bucket.openDownloadStream(file._id)) chunks.push(chunk);
    return Buffer.concat(chunks);
}

async function writeStaticFile(assetKey, assetPath, contents) {
    const destination = safeStaticFilePath(staticRoot, assetKey, assetPath);
    await fs.mkdir(path.dirname(destination), { recursive: true });
    await fs.writeFile(destination, contents);
}

async function getLatestFiles(bucket) {
    const files = await bucket.find().sort({ uploadDate: 1 }).toArray();
    const latestByFilename = new Map();
    for (const file of files) latestByFilename.set(file.filename, file);
    return { latestByFilename, allFiles: files };
}

function gridFsFilename(templateId, relativePath) {
    return `template-assets/${encodeURIComponent(String(templateId))}/${relativePath}`;
}

async function exportTemplateAssets(bucket, templates, latestByFilename) {
    let exportedImages = 0;
    let exportedAppFiles = 0;
    const migratedTemplates = [];

    for (const template of templates) {
        const templateId = String(template.id);
        const assetKey = templateAssetKey(templateId);
        const assetPrefix = `template-assets/${encodeURIComponent(templateId)}/`;
        const summary = { ...template, assetKey, staticAssets: true };

        async function exportImage(value, gridFsPath, relativePrefix) {
            const embeddedImage = parseDataUri(value);
            let contents;
            let contentType;

            if (embeddedImage) {
                contents = embeddedImage.contents;
                contentType = embeddedImage.contentType;
            } else if (typeof value === 'string' && value.startsWith('/api/assets/static/')) {
                const match = value.match(/^\/api\/assets\/static\/templates\/([a-f0-9]+)\/(.+)$/);
                if (!match) throw new Error(`Invalid static asset URL: ${value}`);
                const relativePath = normalizeAppAssetPath(match[2]);
                await fs.access(safeStaticFilePath(staticRoot, match[1], relativePath));
                return value;
            } else if (typeof value === 'string' && value.startsWith('/api/assets/')) {
                const file = latestByFilename.get(gridFsFilename(templateId, gridFsPath));
                if (!file) {
                    throw new Error(`Missing GridFS asset for template ${templateId}: ${gridFsPath}`);
                }
                contents = await readFile(bucket, file);
                contentType = file.metadata?.contentType;
            } else {
                return value;
            }

            contentType = imageContentType(contents, contentType);
            if (!String(contentType).startsWith('image/')) {
                throw new Error(`Expected an image for template ${templateId}: ${gridFsPath}`);
            }
            const relativePath = `${relativePrefix}${imageExtension(contentType)}`;
            await writeStaticFile(assetKey, relativePath, contents);
            exportedImages += 1;
            return staticAssetUrl(assetKey, relativePath);
        }

        summary.image = await exportImage(summary.image, 'image', 'cover');
        if (Array.isArray(summary.gallery)) {
            const migratedGallery = [];
            for (let index = 0; index < summary.gallery.length; index += 1) {
                migratedGallery.push(await exportImage(
                    summary.gallery[index],
                    `gallery/${index}`,
                    `gallery/${index}`
                ));
            }
            summary.gallery = migratedGallery;
        }

        const appFilePrefix = `${assetPrefix}app/`;
        const appFiles = [...latestByFilename.entries()]
            .filter(([filename]) => filename.startsWith(appFilePrefix));
        const exportedPaths = new Set();
        for (const [filename, file] of appFiles) {
            const storedPath = filename.slice(appFilePrefix.length);
            const relativePath = normalizeAppAssetPath(storedPath);
            const contents = await readFile(bucket, file);
            await writeStaticFile(assetKey, `app/${relativePath}`, contents);
            exportedPaths.add(relativePath);
            exportedAppFiles += 1;
        }

        if (summary.appData && typeof summary.appData === 'object' && !Array.isArray(summary.appData)) {
            for (const [storedPath, value] of Object.entries(summary.appData)) {
                const relativePath = normalizeAppAssetPath(storedPath);
                if (exportedPaths.has(relativePath)) continue;
                if (typeof value !== 'string') {
                    throw new TypeError(`Template app asset "${storedPath}" must be a string`);
                }
                const embeddedAsset = parseDataUri(value);
                const contents = embeddedAsset
                    ? embeddedAsset.contents
                    : Buffer.from(value);
                await writeStaticFile(assetKey, `app/${relativePath}`, contents);
                exportedPaths.add(relativePath);
                exportedAppFiles += 1;
            }
        }

        const htmlEntry = [...exportedPaths].find((assetPath) =>
            assetPath.toLowerCase() === 'index.html'
        ) || [...exportedPaths].find((assetPath) =>
            path.posix.basename(assetPath).toLowerCase() === 'index.html'
        ) || [...exportedPaths].find((assetPath) => /\.html?$/i.test(assetPath));
        if (exportedPaths.size) {
            summary.hasAppData = true;
            const declaredEntry = summary.appEntry
                ? normalizeAppAssetPath(summary.appEntry)
                : '';
            if (declaredEntry && exportedPaths.has(declaredEntry)) {
                summary.appEntry = declaredEntry;
            } else if (htmlEntry) {
                summary.appEntry = htmlEntry;
            } else if (declaredEntry) {
                throw new Error(`Missing app entry "${declaredEntry}" for template ${templateId}`);
            }
        }
        delete summary.appData;
        migratedTemplates.push(summary);
    }

    return {
        templates: migratedTemplates,
        exportedImages,
        exportedAppFiles
    };
}

async function saveTemplates(bucket, templates) {
    const upload = bucket.openUploadStream('cm_templates');
    const completed = new Promise((resolve, reject) => {
        upload.once('finish', resolve);
        upload.once('error', reject);
    });
    upload.end(JSON.stringify(templates));
    await completed;

    const previousFiles = await bucket.find({
        filename: 'cm_templates',
        _id: { $ne: upload.id }
    }).toArray();
    await Promise.all(previousFiles.map((file) => bucket.delete(file._id)));
}

async function run(mode) {
    if (!process.env.MONGODB_URI) {
        throw new Error('MONGODB_URI is required');
    }

    const client = new MongoClient(process.env.MONGODB_URI);
    try {
        await client.connect();
        const bucket = new GridFSBucket(client.db(databaseName), { bucketName });
        const { latestByFilename, allFiles } = await getLatestFiles(bucket);
        const templateFile = latestByFilename.get('cm_templates');
        if (!templateFile) throw new Error('GridFS file "cm_templates" was not found');

        const templates = JSON.parse((await readFile(bucket, templateFile)).toString('utf8'));
        if (!Array.isArray(templates)) throw new Error('"cm_templates" must contain an array');

        const result = await exportTemplateAssets(bucket, templates, latestByFilename);
        console.log(`Exported ${result.exportedImages} cover/gallery images and ${result.exportedAppFiles} app files.`);

        if (mode === 'apply') {
            await saveTemplates(bucket, result.templates);
            console.log('Updated cm_templates to reference the static assets.');
            console.log('Keep GridFS assets until the static deployment has been verified, then run --cleanup.');
        } else if (mode === 'cleanup') {
            const templateIds = new Set(templates.map((template) =>
                `template-assets/${encodeURIComponent(String(template.id))}/`
            ));
            const oldAssets = allFiles.filter((file) =>
                [...templateIds].some((prefix) => file.filename.startsWith(prefix))
            );
            await Promise.all(oldAssets.map((file) => bucket.delete(file._id)));
            console.log(`Removed ${oldAssets.length} old template asset files from GridFS.`);
        } else {
            console.log('Static files exported. Deploy them before running --apply --confirm-static-deployed.');
        }
    } finally {
        await client.close();
    }
}

const args = process.argv.slice(2);
const modeFlags = args.filter((arg) => ['--export', '--apply', '--cleanup'].includes(arg));
if (modeFlags.length !== 1) {
    console.error('Usage: node migrate-assets-to-static.js --export | --apply --confirm-static-deployed | --cleanup --confirm-static-deployed');
    process.exitCode = 1;
} else {
    const mode = modeFlags[0].slice(2);
    if (mode !== 'export' && !args.includes('--confirm-static-deployed')) {
        console.error(`Refusing --${mode} before the static asset deployment is live. Pass --confirm-static-deployed after deployment.`);
        process.exitCode = 1;
    } else {
        run(mode).catch((error) => {
            console.error('Static asset migration failed:', error);
            process.exitCode = 1;
        });
    }
}
