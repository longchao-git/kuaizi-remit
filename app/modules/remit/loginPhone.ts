import { getCountryCallingCode, parsePhoneNumberFromString } from "libphonenumber-js/max";
import type { CountryCode } from "libphonenumber-js";

// 欧元区 21 个成员国（含 2026 年加入的保加利亚）及中国大陆。
const regionNames = [
  ["ES", "西班牙", "Spain España"],
  ["IT", "意大利", "Italy Italia"],
  ["FR", "法国", "France"],
  ["NL", "荷兰", "Netherlands Nederland"],
  ["CN", "中国大陆", "China"],
  ["AT", "奥地利", "Austria Österreich"],
  ["BE", "比利时", "Belgium Belgique België"],
  ["BG", "保加利亚", "Bulgaria България"],
  ["HR", "克罗地亚", "Croatia Hrvatska"],
  ["CY", "塞浦路斯", "Cyprus"],
  ["EE", "爱沙尼亚", "Estonia Eesti"],
  ["FI", "芬兰", "Finland Suomi"],
  ["DE", "德国", "Germany Deutschland"],
  ["GR", "希腊", "Greece"],
  ["IE", "爱尔兰", "Ireland"],
  ["LV", "拉脱维亚", "Latvia Latvija"],
  ["LT", "立陶宛", "Lithuania Lietuva"],
  ["LU", "卢森堡", "Luxembourg"],
  ["MT", "马耳他", "Malta"],
  ["PT", "葡萄牙", "Portugal"],
  ["SK", "斯洛伐克", "Slovakia Slovensko"],
  ["SI", "斯洛文尼亚", "Slovenia Slovenija"],
] as const satisfies ReadonlyArray<readonly [CountryCode, string, string]>;

export const loginRegions = regionNames.map(([iso, label, aliases]) => ({
  iso,
  label,
  aliases,
  dial: `+${getCountryCallingCode(iso)}`,
  flag: `/static/remit/flags/${iso.toLowerCase()}.png`,
}));

export type LoginRegion = (typeof loginRegions)[number];

export function normalizeLoginMobile(input: string, region: LoginRegion): string | undefined {
  const phone = parsePhoneNumberFromString(input, { defaultCountry: region.iso, extract: false });
  if (!phone || phone.country !== region.iso || !phone.isValid()) return;
  const type = phone.getType();
  if (type === "MOBILE" || type === "FIXED_LINE_OR_MOBILE") return phone.number;
}
