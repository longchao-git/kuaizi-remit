import { downloadMemberFile } from '@/request/member-file-download';

export function downloadMemberData(): Promise<string | undefined> {
  return downloadMemberFile({
    path: 'app/account/data-export',
    filename: 'kuaizi-remit-personal-data.json',
    mediaType: 'application/json',
    errorMessage: '个人数据下载失败，请稍后重试',
  });
}
