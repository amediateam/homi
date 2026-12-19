import { ownersRoute } from "../owners-route";

const { Page, generateMetadata } = ownersRoute("uz");

export const viewport = { themeColor: "#ffffff" };
export { Page as default, generateMetadata };
