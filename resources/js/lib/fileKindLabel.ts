import { previewKind } from '@/lib/fileKinds';
import { fileExtension, fileIcon } from '@/lib/files';

type Translate = (key: string, named?: Record<string, unknown>) => string;

/** What a file is, in words: "Image (WEBP)", "Folder", "Archive (ZIP)". */
export function fileKindLabel(
    t: Translate,
    source: {
        name: string;
        type: 'file' | 'folder';
        mime_type: string | null;
        is_image: boolean;
    },
): string {
    if (source.type === 'folder') {
        return t('details.kinds.folder');
    }

    let kind: string;

    if (fileIcon(source) === 'folder_zip') {
        kind = 'archive';
    } else {
        const preview = previewKind(source.name, source.mime_type);

        kind = preview === 'none' ? 'file' : preview;
    }

    const label = t(`details.kinds.${kind}`);
    const ext = fileExtension(source.name);

    return ext
        ? t('details.kindWithExtension', {
              kind: label,
              ext: ext.toUpperCase(),
          })
        : label;
}
