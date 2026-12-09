# 回单内嵌字体

`remit-receipt.ttf` 从 Google Fonts 的 Noto Sans SC Regular 子集转换而来，重命名为 Kuaizi Receipt。它包含 PDF 模板和凭证字段使用的中文及可打印 ASCII 字符。字体授权见 [OFL-NotoSansSC.txt](OFL-NotoSansSC.txt)，上游见 [Noto Sans SC](https://github.com/google/fonts/tree/main/ofl/notosanssc)。

增补 PDF 字段时，可以用 Google Fonts 的 `text` 参数获取含模板字符及可打印 ASCII 的静态子集，再用 FontTools 转换为 TrueType。保留授权与版权声明，并重新运行 PDF 中文字形及单页渲染检查。
