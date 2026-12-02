// Stand-in for '@inertiajs/vue3' so real page components can be server-rendered in a plain Node test.
// It reproduces only the SHAPES the pages touch (Head, Link, usePage, useForm, router) — enough to catch a
// template that reads a variable the script never defined, a prop that was renamed on the server, or a
// computed that throws on an empty list. It is not a substitute for a browser.
import { defineComponent, h, reactive } from 'vue';

export const pageState = reactive({ props: {}, url: '/' });

export function setPageProps(props) {
    pageState.props = props;
}

export const Head = defineComponent({ name: 'Head', render: () => null });

export const Link = defineComponent({
    name: 'Link',
    props: { href: { type: String, default: '#' } },
    setup(props, { slots }) {
        return () => h('a', { href: props.href }, slots.default?.());
    },
});

export const usePage = () => pageState;

export function useForm(initial = {}) {
    const form = reactive({
        ...JSON.parse(JSON.stringify(initial)),
        errors: {},
        processing: false,
        hasErrors: false,
        isDirty: false,
        wasSuccessful: false,
        recentlySuccessful: false,
        reset() {},
        clearErrors() {},
        setError() {},
        transform() { return form; },
        post() {}, put() {}, patch() {}, delete() {}, get() {}, submit() {},
    });
    return form;
}

export const router = {
    get() {}, post() {}, put() {}, patch() {}, delete() {}, reload() {}, visit() {},
    on: () => () => {},
};

// Ziggy's global route(): route('name', params) -> a URL string; route() -> the helper object.
globalThis.route = (name, params) => {
    if (name === undefined) return { has: () => true, current: () => false };
    const suffix = params === undefined ? '' : `/${typeof params === 'object' ? JSON.stringify(params) : params}`;
    return `/${name}${suffix}`;
};
