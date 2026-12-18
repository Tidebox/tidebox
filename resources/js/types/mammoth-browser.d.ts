/**
 * The browser bundle of mammoth (a UMD script without its own typings).
 * Only what the DOCX viewer uses is declared.
 */
declare module 'mammoth/mammoth.browser.min.js' {
    interface MammothMessage {
        type: 'warning' | 'error';
        message: string;
    }

    interface MammothResult {
        value: string;
        messages: MammothMessage[];
    }

    interface MammothImageConverter {
        __mammothBrand: 'ImageConverter';
    }

    interface MammothOptions {
        styleMap?: string | string[];
        includeEmbeddedStyleMap?: boolean;
        includeDefaultStyleMap?: boolean;
        convertImage?: MammothImageConverter;
        ignoreEmptyParagraphs?: boolean;
        idPrefix?: string;
        externalFileAccess?: boolean;
    }

    interface Mammoth {
        convertToHtml(
            input: { arrayBuffer: ArrayBuffer },
            options?: MammothOptions,
        ): Promise<MammothResult>;
        images: {
            dataUri: MammothImageConverter;
        };
    }

    const mammoth: Mammoth;

    export default mammoth;
}
