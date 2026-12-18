import type { InertiaLinkProps } from '@inertiajs/vue3';
import { clsx } from 'clsx';
import type { ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

/*
 * tailwind-merge, taught the design-system names of resources/css/app.css,
 * so a class passed to a component replaces the component's own instead of
 * both landing on the element: `rounded-dialog` is a radius, the
 * `shadow-elevation-*` levels are shadows (not shadow colours), and the
 * `type-*` scale is one group (a later type role wins).
 */
const twMerge = extendTailwindMerge<'type-scale'>({
    extend: {
        theme: {
            radius: ['dialog'],
            shadow: [
                'elevation-1',
                'elevation-2',
                'elevation-3',
                'elevation-4',
                'elevation-5',
            ],
        },
        classGroups: {
            'type-scale': [
                {
                    type: [
                        'display-large',
                        'display-medium',
                        'display-small',
                        'headline-large',
                        'headline-medium',
                        'headline-small',
                        'title-large',
                        'title-medium',
                        'title-small',
                        'body-large',
                        'body-medium',
                        'body-small',
                        'label-large',
                        'label-medium',
                        'label-small',
                    ],
                },
            ],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(href: NonNullable<InertiaLinkProps['href']>) {
    return typeof href === 'string' ? href : href?.url;
}
