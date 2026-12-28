/** @type {import('dependency-cruiser').IConfiguration} */
module.exports = {
    forbidden: [
        {
            name: 'no-circular',
            severity: 'error',
            comment: 'Frontend modules must form an acyclic dependency graph.',
            from: {
                path: '^src/',
            },
            to: {
                path: '^src/',
                circular: true,
            },
        },
    ],
    options: {
        doNotFollow: {
            path: 'node_modules',
        },
        moduleSystems: ['es6', 'cjs'],
        tsConfig: {
            fileName: 'tsconfig.json',
        },
        enhancedResolveOptions: {
            extensions: ['.js', '.jsx', '.ts', '.tsx', '.json'],
        },
    },
};
