// torsade/vite.config.ts
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import type { OutputBundle, Plugin } from 'vite-plus';
import { defineConfig, lazyPlugins } from 'vite-plus';

// What is embedded in the build and asks that its licence travels with it:
// the typefaces, and the engine that lays the diagrams out. Each licence is
// copied as the installed package provides it, under the name given.
const EMBEDDED_LICENCES = [
    { file: 'barlow-LICENSE.txt', from: '@fontsource/barlow/LICENSE' },
    {
        file: 'ibm-plex-mono-LICENSE.txt',
        from: '@fontsource/ibm-plex-mono/LICENSE',
    },
    { file: 'elkjs-LICENSE.txt', from: 'elkjs/LICENSE.md' },
];

// The minification drops the notices the packages carry in their sources,
// while most of their licences ask that the notice travels with every copy.
// Each build of the browser therefore lists every package it embeds, with
// the text of its licence, in this file at the root of the repository. It
// is shipped at the root of the archive and never under public/: it names
// each package with its version, which no visitor who is not signed in may
// read.
const THIRD_PARTY_LICENCES = 'THIRD-PARTY-LICENSES.txt';

// The stylesheet of the interface. The packages it imports are in the CSS
// of the build, and are modules of no script.
const STYLESHEET = 'resources/css/app.css';

// The package that provides Vite, and with it the bundler: the code of its
// virtual modules (its runtime, the helper that preloads chunks) is its own.
const BUNDLER = 'vite';

// The files of a package that hold its licence, whatever their case.
const LICENCE_FILE = /^(licen[cs]e|copying)/i;

// The packages of the worker that lays the diagrams out. It is built apart,
// with plugins of its own, while the pages are transformed: its list is
// complete before the files of the pages are produced.
const workerPackages = new Set<string>();

// A path with forward slashes, the way the bundler writes the paths of its
// modules on every system.
const slashed = (file: string): string => file.replaceAll('\\', '/');

// The folder of the package a file belongs to: the last node_modules/ of its
// path, then the name of the package, scope included. Null for a file of
// the application.
const packageFolderOf = (file: string): string | null => {
    const normalized = slashed(file);
    const marker = normalized.lastIndexOf('/node_modules/');

    if (marker === -1) {
        return null;
    }

    const start = marker + '/node_modules/'.length;
    const segments = normalized.slice(start).split('/');
    const length = segments[0].startsWith('@') ? 2 : 1;

    return `${normalized.slice(0, start)}${segments.slice(0, length).join('/')}`;
};

// The folders of the packages a bundle embeds: those of the modules each
// script renders, and of the stylesheets a script imports, whose content
// goes to the CSS of the build and none to the script; those the files of
// the build are copied from (the typefaces); and the bundler, for its
// virtual modules.
const collectPackages = (
    bundle: OutputBundle,
    root: string,
    into: Set<string>,
): void => {
    const add = (file: string): void => {
        const folder = packageFolderOf(file);

        if (folder !== null) {
            into.add(folder);
        }
    };

    for (const file of Object.values(bundle)) {
        if (file.type === 'asset') {
            for (const original of file.originalFileNames) {
                add(path.resolve(root, original));
            }

            continue;
        }

        for (const [id, module] of Object.entries(file.modules)) {
            const source = id.split('?')[0];

            if (id.startsWith('\0')) {
                into.add(slashed(path.join(root, 'node_modules', BUNDLER)));
            } else if (module.renderedLength > 0 || source.endsWith('.css')) {
                add(source);
            }
        }
    }
};

// The folders of the packages a stylesheet imports, with those of the
// stylesheets of the application it imports in turn.
const stylesheetPackages = (
    root: string,
    file: string,
    seen = new Set<string>(),
): string[] => {
    if (seen.has(file)) {
        return [];
    }

    seen.add(file);

    const folders: string[] = [];
    const imports = readFileSync(file, 'utf8').matchAll(
        /@import\s+(?:url\(\s*)?['"]([^'"]+)['"]/g,
    );

    for (const [, specifier] of imports) {
        if (specifier.startsWith('.')) {
            folders.push(
                ...stylesheetPackages(
                    root,
                    path.resolve(path.dirname(file), specifier),
                    seen,
                ),
            );
        } else if (!/^([a-z][a-z0-9+.-]*:|\/)/i.test(specifier)) {
            const segments = specifier.split('/');
            const length = specifier.startsWith('@') ? 2 : 1;

            folders.push(
                slashed(
                    path.join(
                        root,
                        'node_modules',
                        ...segments.slice(0, length),
                    ),
                ),
            );
        }
    }

    return folders;
};

type EmbeddedPackage = {
    name: string;
    version: string;
    licence: string;
    folder: string;
};

// The name, version and licence a package declares. A package that does
// not say under which licence it comes cannot be shipped: the build stops.
const readPackage = (folder: string): EmbeddedPackage => {
    const manifest = JSON.parse(
        readFileSync(path.join(folder, 'package.json'), 'utf8'),
    ) as { name?: unknown; version?: unknown; license?: unknown };
    const name =
        typeof manifest.name === 'string'
            ? manifest.name
            : path.basename(folder);
    const version =
        typeof manifest.version === 'string' ? manifest.version : '';

    if (
        typeof manifest.license !== 'string' ||
        manifest.license.trim() === ''
    ) {
        throw new Error(
            `${name} ${version} declares no licence identifier in ${path.join(folder, 'package.json')}.`,
        );
    }

    return { name, version, licence: manifest.license.trim(), folder };
};

const compareText = (a: string, b: string): number =>
    a < b ? -1 : a > b ? 1 : 0;

// Versions compared part by part, numbers as numbers: 1.10.0 after 1.9.2.
const compareVersions = (a: string, b: string): number => {
    const left = a.split(/[.+-]/);
    const right = b.split(/[.+-]/);

    for (let index = 0; index < Math.max(left.length, right.length); index++) {
        const x = left[index] ?? '';
        const y = right[index] ?? '';
        const difference =
            /^\d+$/.test(x) && /^\d+$/.test(y)
                ? Number(x) - Number(y)
                : compareText(x, y);

        if (difference !== 0) {
            return difference;
        }
    }

    return 0;
};

// A text as the file holds it, with line feeds only and one at its end.
const normalizeText = (text: string): string =>
    `${(text.charCodeAt(0) === 0xfeff ? text.slice(1) : text).replace(/\r\n?/g, '\n').trimEnd()}\n`;

// One block per package and version, sorted by name then version: the same
// packages always give the same file.
const renderLicences = (folders: Iterable<string>): string => {
    const packages = new Map<string, EmbeddedPackage>();

    for (const folder of [...folders].sort(compareText)) {
        const embedded = readPackage(folder);
        const key = `${embedded.name}\0${embedded.version}`;

        if (!packages.has(key)) {
            packages.set(key, embedded);
        }
    }

    const sorted = [...packages.values()].sort(
        (a, b) =>
            compareText(a.name, b.name) ||
            compareVersions(a.version, b.version),
    );
    const rule = '='.repeat(80);
    const blocks = sorted.map((embedded) => {
        const files = readdirSync(embedded.folder, { withFileTypes: true })
            .filter((entry) => entry.isFile() && LICENCE_FILE.test(entry.name))
            .map((entry) => entry.name)
            .sort(compareText);
        const head = [
            rule,
            `Package: ${embedded.name}`,
            `Version: ${embedded.version}`,
            `Licence: ${embedded.licence}`,
        ].join('\n');

        if (files.length === 0) {
            return `${head}\n\nThis package ships no licence file.\n`;
        }

        const texts = files.map(
            (file) =>
                `File: ${file}\n\n${normalizeText(readFileSync(path.join(embedded.folder, file), 'utf8'))}`,
        );

        return `${head}\n\n${texts.join('\n')}`;
    });

    return [
        [
            'Third-party packages embedded in the compiled front end of Torsade',
            '',
            'The scripts and the stylesheets of the front end hold the code of the',
            'packages below, and its typefaces are copied from theirs. For each',
            'package: its name, its version, the identifier of its licence in its',
            'package.json, then the full text of the licence files it ships.',
            '',
            `${sorted.length} packages.`,
            '',
        ].join('\n'),
        ...blocks,
    ].join('\n');
};

// At each build of the browser, the licences of the typefaces and of the
// engine of the diagrams are copied next to the files of the build,
// copyright notices included, and the list of the third-party packages is
// written once the files are produced. The worker has its own instance,
// which only collects. A package without its licence fails the build.
const embeddedLicences = (part: 'pages' | 'worker'): Plugin => {
    let forTheBrowser = true;
    let root = process.cwd();
    let list: string | null = null;

    return {
        name: `torsade:embedded-licences-${part}`,
        apply: 'build',
        configResolved(config) {
            forTheBrowser = !config.build.ssr;
            root = config.root;
        },
        buildStart() {
            if (part === 'pages') {
                workerPackages.clear();
                list = null;
            }
        },
        generateBundle(_options, bundle) {
            if (!forTheBrowser) {
                return;
            }

            if (part === 'worker') {
                collectPackages(bundle, root, workerPackages);

                return;
            }

            for (const licence of EMBEDDED_LICENCES) {
                this.emitFile({
                    type: 'asset',
                    fileName: `assets/${licence.file}`,
                    source: readFileSync(
                        fileURLToPath(
                            new URL(
                                `./node_modules/${licence.from}`,
                                import.meta.url,
                            ),
                        ),
                    ),
                });
            }

            const folders = new Set(workerPackages);

            collectPackages(bundle, root, folders);

            for (const folder of stylesheetPackages(
                root,
                path.join(root, STYLESHEET),
            )) {
                folders.add(folder);
            }

            try {
                list = renderLicences(folders);
            } catch (error) {
                this.error(
                    error instanceof Error ? error.message : String(error),
                );
            }
        },
        writeBundle() {
            if (list !== null) {
                writeFileSync(path.join(root, THIRD_PARTY_LICENCES), list);
            }
        },
    };
};

export default defineConfig({
    worker: {
        plugins: () => [embeddedLicences('worker')],
    },
    build: {
        // Every file of the build is served from the application, never
        // written into another as a data: address, which the policy of the
        // fonts and the images does not allow.
        assetsInlineLimit: 0,
    },
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
        embeddedLicences('pages'),
    ]),
    server: {
        watch: {
            ignored: ['**/vendor/**'],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
