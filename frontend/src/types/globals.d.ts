type CommunityTourRuntimeData = {
  apiUrl?: string;
  nonce?: string;
  shareToken?: string;
  stadiaApiKey?: string;
  googleMapsApiKey?: string;
  googleMapId?: string;
  stadiaRoutesAvailable?: boolean;
  googleRoutesAvailable?: boolean;
  [key: string]: unknown;
};

declare global {
  interface Window {
    communityTourData?: CommunityTourRuntimeData;
    communityTourAdminData?: CommunityTourRuntimeData;
  }
}

export {};
