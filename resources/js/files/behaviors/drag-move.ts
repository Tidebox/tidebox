import { useFileDrag } from '@/composables/useFileDrag';
import type { FileBehavior } from '@/files/registry';

/**
 * Drag items onto a folder or a breadcrumb entry to move them there (copy
 * with Ctrl or Alt held). Desktop and folder listing only; see
 * composables/useFileDrag.ts.
 */
const install: FileBehavior = (files) => useFileDrag(files);

export default install;
