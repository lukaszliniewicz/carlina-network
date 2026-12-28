export const canStartDriveAdoption = (basicIsDirty: boolean, syllabusIsDirty: boolean): boolean =>
    !basicIsDirty && !syllabusIsDirty;

export const isPlausibleGoogleDriveFileId = (value: string): boolean =>
    /^[A-Za-z0-9_-]{10,255}$/.test(value.trim());
