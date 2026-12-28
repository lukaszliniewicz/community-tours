import { useState } from 'react';

import { useToast } from '../../context/ToastContext';

/** Asks before a story goes out without the files that did not upload. */
export function useFailedUploads() {
  const { confirmAction } = useToast();
  const [failedCount, setFailedCount] = useState(0);

  const confirmWithoutFailed = async () => failedCount === 0 || confirmAction(
    `${failedCount} ${failedCount === 1 ? 'file' : 'files'} did not upload. Go on without ${failedCount === 1 ? 'it' : 'them'}?`,
    'Some files are missing', 'Go on without',
  );
  return { confirmWithoutFailed, setFailedCount };
}
