import type { InjectionKey } from 'vue';

/** One folder of the picker tree. `id` null is the root ("My Files"). */
export interface TreeNode {
    id: string | null;
    name: string;
    hasChildren: boolean;
    /** A public link on the folder is still valid. */
    hasShare: boolean;
    /** Loaded child folders; null until the node is opened. */
    children: TreeNode[] | null;
    expanded: boolean;
    loading: boolean;
    /** The last attempt to load the children failed. */
    failed: boolean;
}

/** What FolderTree.vue hands to its (recursive) nodes. */
export interface FolderTreeContext {
    isSelected: (node: TreeNode) => boolean;
    /** Not a possible destination (a folder that is being moved). */
    isDisabled: (node: TreeNode) => boolean;
    /** Where the items are now. */
    isMarked: (node: TreeNode) => boolean;
    /** The top of the tree ("My Files" or a shared folder). */
    isRoot: (node: TreeNode) => boolean;
    /** Label next to a disabled folder ("being moved", "being copied"). */
    disabledLabel: () => string;
    select: (node: TreeNode) => void;
    toggle: (node: TreeNode) => void;
    retry: (node: TreeNode) => void;
}

export const folderTreeKey: InjectionKey<FolderTreeContext> = Symbol(
    'tidebox-folder-tree',
);
