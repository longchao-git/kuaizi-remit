import { BASE_URL } from '@/config/api';
import { deviceSignatureHeaders } from '@/request/device-signature';
import { UnauthorizedError } from '@/request/http';
import { sessionService } from '@/shared/session/application/SessionService';

const filename = 'kuaizi-remit-personal-data.json';

function downloadError(status: number): Error {
  if (status === 401) return new UnauthorizedError();
  if (status === 429) return new Error('下载过于频繁，请稍后重试');
  return new Error('个人数据下载失败，请稍后重试');
}

export async function downloadMemberData(): Promise<string | undefined> {
  const token = sessionService.getToken();
  if (!token) throw new UnauthorizedError();
  const url = `${BASE_URL}app/account/data-export`;
  const headers = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    Authorization: `Bearer ${token}`,
    ...deviceSignatureHeaders(url, 'GET', '', token),
  };

  // #ifdef APP-PLUS
  return new Promise((resolve, reject) => {
    const filenameWithTime = `${Date.now()}-${filename}`;
    const download = plus.downloader.createDownload(url, {
      filename: `_downloads/${filenameWithTime}`,
      retry: 0,
      timeout: 60,
    }, (result, status) => {
      if (status === 200 && result.filename) resolve(result.filename);
      else {
        if (result.filename) {
          plus.io.resolveLocalFileSystemURL(result.filename, entry => entry.remove(() => {}, () => {}), () => {});
        }
        reject(downloadError(status));
      }
    });
    for (const [name, value] of Object.entries(headers)) download.setRequestHeader(name, value);
    download.start();
  });
  // #endif

  // #ifdef H5
  const response = await fetch(url, { headers, redirect: 'error' });
  if (!response.ok) throw downloadError(response.status);
  const href = URL.createObjectURL(await response.blob());
  const link = document.createElement('a');
  link.href = href;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(href), 30_000);
  return undefined;
  // #endif

  // #ifndef APP-PLUS || H5
  throw new Error('请在 App 或浏览器下载个人数据');
  // #endif
}
