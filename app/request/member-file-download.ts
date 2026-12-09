import { BASE_URL } from '@/config/api';
import { sessionService } from '@/shared/session/application/SessionService';
import { deviceSignatureHeaders } from './device-signature';
import { UnauthorizedError } from './http';

interface DownloadOptions {
  path: string;
  filename: string;
  mediaType: string;
  errorMessage: string;
  unavailableMessage?: string;
}

export class MemberDownloadError extends Error {
  constructor(readonly status: number, message: string) {
    super(message);
    this.name = 'MemberDownloadError';
  }
}

export async function downloadMemberFile(options: DownloadOptions): Promise<string | undefined> {
  const token = sessionService.getToken();
  if (!token) throw new UnauthorizedError();
  const url = BASE_URL + options.path;
  const headers = {
    Accept: options.mediaType,
    'Content-Type': 'application/json',
    Authorization: `Bearer ${token}`,
    ...deviceSignatureHeaders(url, 'GET', '', token),
  };
  const typeMatches = (type?: string | null) => type?.split(';')[0]?.trim().toLowerCase() === options.mediaType;
  const failure = (status: number): Error => {
    if (status === 401 || token !== sessionService.getToken()) return new UnauthorizedError();
    if (status === 429) return new MemberDownloadError(status, '下载过于频繁，请稍后重试');
    if ((status === 404 || status === 409) && options.unavailableMessage) {
      return new MemberDownloadError(status, options.unavailableMessage);
    }
    return new MemberDownloadError(status, options.errorMessage);
  };

  // #ifdef APP-PLUS
  return new Promise((resolve, reject) => {
    const filenameWithTime = `${Date.now()}-${options.filename}`;
    const download = plus.downloader.createDownload(url, {
      filename: `_downloads/${filenameWithTime}`,
      retry: 0,
      timeout: 60,
    }, (result, status) => {
      if (status === 200 && result.filename && typeMatches(result.getResponseHeader('Content-Type'))
        && sessionService.getToken() === token) {
        resolve(result.filename);
        return;
      }
      if (result.filename) {
        plus.io.resolveLocalFileSystemURL(result.filename, entry => entry.remove(() => {}, () => {}), () => {});
      }
      reject(failure(status));
    });
    for (const [name, value] of Object.entries(headers)) download.setRequestHeader(name, value);
    download.start();
  });
  // #endif

  // #ifdef H5
  const response = await fetch(url, { headers, redirect: 'error' });
  if (response.status !== 200 || !typeMatches(response.headers.get('Content-Type'))) throw failure(response.status);
  const file = await response.blob();
  if (sessionService.getToken() !== token) throw new UnauthorizedError();
  const href = URL.createObjectURL(file);
  const link = document.createElement('a');
  link.href = href;
  link.download = options.filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(href), 30_000);
  return undefined;
  // #endif

  // #ifndef APP-PLUS || H5
  throw new Error('请在 App 或浏览器下载文件');
  // #endif
}
