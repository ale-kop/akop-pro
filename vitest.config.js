import { defineConfig } from 'vitest/config';

// Its own config rather than a `test` key in vite.config.js: that file loads
// the Laravel and image-optimizer plugins, which have nothing to do in a test
// run. jsdom gives the modules a real document, so a test types into a real
// <input> and the modules hear real `input`/`beforeinput` events.
export default defineConfig({
    test: {
        environment: 'jsdom',
        include: ['tests/js/**/*.test.js'],
    },
});
