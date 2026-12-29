import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';

const source = ts.transpileModule(readFileSync(new URL('../../resources/js/pages/backend/imports/index.tsx', import.meta.url), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

const searchSource = ts.transpileModule(
    readFileSync(new URL('../../resources/js/pages/backend/imports/import-search.tsx', import.meta.url), 'utf8'),
    {
        compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
    },
).outputText;

function mount(tab) {
    const visits = [];
    let form, select, unmount, before;
    let subscription;
    const index = () => '/admin/imports';
    index.url = index;
    const jsx = (type, props) => {
        if (props.search) {
            form = props.search.props;
            select = props.filters.props;
        }
        return { type, props };
    };
    const modules = {
        react: {
            useRef: (current) => ({ current }),
            useEffect: (effect) => {
                unmount = effect();
            },
        },
        '@inertiajs/react': {
            router: {
                get: (url, query, options) => visits.push({ url, query: { ...query }, options }),
                on: (event, listener) => {
                    if (event === 'before') before = listener;
                    return () => {
                        before = undefined;
                    };
                },
            },
            Head: 'Head',
            Link: 'Link',
            Form: 'Form',
        },
        '@/actions/App/Http/Controllers/Admin/DatasetImportController': { index, store: { form: () => ({}) } },
        '@/hooks/use-import-updates': {
            useImportUpdates: (...args) => {
                subscription = args;
            },
        },
        'react-i18next': { useTranslation: () => ({ t: (key) => key }) },
        'react/jsx-runtime': { jsx, jsxs: jsx },
    };
    const context = { exports: {}, require: (name) => modules[name] ?? new Proxy({}, { get: (_, key) => key }) };
    const search = { ...context, exports: {}, setTimeout, clearTimeout };
    vm.runInNewContext(searchSource, search);
    modules['./import-search'] = search.exports;
    vm.runInNewContext(source, context);
    context.exports.default({
        datasets: [],
        sources: { data: [] },
        summary: { processing: true },
        countries: [],
        imports: { data: [] },
        filters: { tab, state: 'pending', dataset: 42, q: '' },
    });
    function type(value) {
        const input = form.children[0].props;
        input.ref.current = { value };
        input.onChange();
    }
    return {
        subscription: JSON.parse(JSON.stringify(subscription)),
        type,
        visits,
        form,
        select,
        unmount,
        navigate: (async) => before?.({ detail: { visit: { async } } }),
    };
}

test('the sources tab refreshes the source list, choices and summary without delivery history', () => {
    assert.deepEqual(mount('sources').subscription, [
        ['datasets', 'sources', 'summary', 'countries'],
        true,
        { observationProps: ['sources', 'summary', 'counts'] },
    ]);
});

test('the deliveries tab refreshes history and source choices without the hidden source table', () => {
    assert.deepEqual(mount('deliveries').subscription, [['datasets', 'summary', 'imports'], true, { observationProps: ['summary', 'counts'] }]);
});

test('typing searches once after a pause and clearing restores the filtered deliveries', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { type, visits } = mount('deliveries');
    type('Am');
    t.mock.timers.tick(200);
    type('Amsterdam ');
    t.mock.timers.tick(299);
    assert.equal(visits.length, 0);
    t.mock.timers.tick(1);
    assert.equal(visits.length, 1);
    assert.deepEqual(visits[0].query, { tab: 'deliveries', dataset: 42, state: 'pending', q: 'Amsterdam' });
    assert.equal(visits[0].options.replace, true);
    type('');
    t.mock.timers.tick(300);
    assert.equal(visits[1].query.q, null);
});

test('submit and filter changes use the current text immediately and cancel delayed searches', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { type, visits, form, select, unmount } = mount('deliveries');
    type('Utrecht');
    form.onSubmit({ preventDefault() {} });
    assert.equal(visits[0].query.q, 'Utrecht');
    t.mock.timers.tick(300);
    type('Rotterdam');
    select.onValueChange('published');
    assert.deepEqual(visits[1].query, { tab: 'deliveries', dataset: 42, state: 'published', q: 'Rotterdam' });
    t.mock.timers.tick(300);
    type('Den Haag');
    unmount();
    t.mock.timers.tick(300);
    assert.equal(visits.length, 2);
});

test('navigation cancels a pending search but background refreshes do not', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { type, visits, navigate } = mount('deliveries');
    type('Arnhem');
    navigate(false);
    t.mock.timers.tick(300);
    assert.equal(visits.length, 0);
    type('Amsterdam');
    navigate(true);
    t.mock.timers.tick(300);
    assert.equal(visits[0].query.q, 'Amsterdam');
});
