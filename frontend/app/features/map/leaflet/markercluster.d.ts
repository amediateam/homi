/**
 * The Mini App's marker-only subset of markercluster 2.0 for @types/leaflet 1.9. The published declarations use
 * Leaflet 2.0's event types and three-parameter FeatureGroup, which 1.9 cannot resolve correctly.
 */
declare module "leaflet.markercluster" {
  import type { DivIcon, FeatureGroup, FitBoundsOptions, Marker } from "leaflet";

  export interface MarkerCluster {
    getAllChildMarkers(): Marker<unknown>[];
    getElement(): HTMLElement | undefined;
    zoomToBounds(options?: FitBoundsOptions): void;
  }

  export interface MarkerClusterGroupOptions {
    maxClusterRadius: number;
    spiderfyOnMaxZoom: boolean;
    showCoverageOnHover: boolean;
    zoomToBoundsOnClick: boolean;
    iconCreateFunction(cluster: MarkerCluster): DivIcon;
    clusterLabel(cluster: MarkerCluster): string;
  }

  export class MarkerClusterGroup extends FeatureGroup<unknown> {
    constructor(options: MarkerClusterGroupOptions);
    addLayers(markers: Marker<unknown>[]): this;
    removeLayers(markers: Marker<unknown>[]): this;
  }
}
