// Shown while a section's chunk downloads (first open after a reload).
const PageChunkSpinner = () => (
    <div className="flex items-center justify-center h-64">
        <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-[var(--color-primary)]"></div>
    </div>
);

export default PageChunkSpinner;
