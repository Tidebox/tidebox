/**
 * Window events between the shell and the pages.
 *
 * NEW_FOLDER_EVENT: the sidebar's "+ New > New folder" asks the folder
 * listing on screen to open its New folder dialog.
 *
 * NEW_FILE_EVENT: "+ New > New file > ..." asks it to open the New file
 * dialog; `detail` is the kind ('text' or 'markdown').
 */
export const NEW_FOLDER_EVENT = 'tidebox:new-folder';
export const NEW_FILE_EVENT = 'tidebox:new-file';

/** Opens the avatar picker (mounted once, by the shell sidebar). */
export const OPEN_AVATAR_EVENT = 'tidebox:open-avatar';
