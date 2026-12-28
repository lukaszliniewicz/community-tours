import { useState } from 'react';

import { useToast } from '../../context/ToastContext';
import { __, _n, sprintf } from '../../i18n';

/** Asks before a story goes out without the files that did not upload. */
export function useFailedUploads() {
  const { confirmAction } = useToast();
  const [failedCount, setFailedCount] = useState(0);

  const confirmWithoutFailed = async () => failedCount === 0 || confirmAction(
    sprintf(_n('%d file did not upload. Go on without it?', '%d files did not upload. Go on without them?', failedCount), failedCount),
    __('Some files are missing'), __('Go on without'),
  );
  return { confirmWithoutFailed, setFailedCount };
}
