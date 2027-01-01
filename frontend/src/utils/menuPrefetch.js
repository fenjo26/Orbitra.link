import { adminFrameLoader, adminSectionLoaders, sectionLoaders } from './sectionLoaders';
import { createSectionPrefetcher } from './sectionPrefetch';

export const menuPrefetch = createSectionPrefetcher((tab) => {
    if (sectionLoaders[tab]) return [sectionLoaders[tab]];
    if (!tab.startsWith('admin_')) return [];
    return [adminFrameLoader, adminSectionLoaders[tab]].filter(Boolean);
});
