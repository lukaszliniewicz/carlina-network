import path from 'node:path';
import { fileURLToPath } from 'node:url';
import base from './vite.config.ts';
const root = path.dirname(fileURLToPath(import.meta.url));
// Focused build keeps these playback regressions independent of the Library UI harness, so it
// runs with IARF_E2E_NETWORK_ONLY=1 and needs no Library checkout.
export default {
    ...base,
    build: {
        ...base.build,
        rolldownOptions: {
            input: {
                lms: path.join(root, 'harness', 'lms.html'),
                media: path.join(root, 'harness', 'lms-media-delivery.html'),
            },
        },
    },
};
