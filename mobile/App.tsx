import React, { useState } from 'react';
import { DashboardScreen } from './screens/DashboardScreen';
import { LoginScreen, MobileSession } from './screens/LoginScreen';
import { ResellerDashboardScreen } from './screens/ResellerDashboardScreen';
import { api } from './services/api';

export default function App() {
  const [session, setSession] = useState<MobileSession | null>(null);

  const handleLogout = () => {
    void api
      .logout()
      .catch(() => undefined)
      .finally(() => {
        api.setAuthToken(null);
        setSession(null);
      });
  };

  if (!session) {
    return <LoginScreen onAuthenticated={setSession} />;
  }

  if (session.role === 'reseller' && session.resellerId !== undefined) {
    return (
      <ResellerDashboardScreen
        resellerId={session.resellerId}
        tenantId={session.tenantId}
        onLogout={handleLogout}
      />
    );
  }

  return <DashboardScreen onLogout={handleLogout} />;
}
