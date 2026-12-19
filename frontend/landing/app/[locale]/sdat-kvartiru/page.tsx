import { ownersRoute } from "../owners-route";

const { Page, generateMetadata } = ownersRoute("ru");

export const viewport = { themeColor: "#ffffff" };
export { Page as default, generateMetadata };
